<?php

declare(strict_types=1);

namespace Drupal\models_3d_scene;

use Drupal\models_3d\Mesh;

/**
 * Validates and repacks private geometry without extracting named files.
 *
 * The ZIP envelope checks follow the Upload Guard package inspector. This
 * profile allows larger scenes, polygon meshes and an optional scene.json.
 */
final class SceneArchive {

  private const MAX_BYTES = 67108864;
  private const MAX_EXPANDED = 100663296;
  private const MAX_ENTRIES = 96;
  private const MAX_RATIO = 100;
  private const MAX_METADATA = 1048576;

  /**
   * Scans an immutable archive snapshot and each bounded member.
   *
   * Pass an authorized private local file and a scanner that throws on
   * failure and returns TRUE or NULL on success. Supply the preview digest
   * when confirming. Validate the scene schema and any referenced members
   * before display and before saving a revision.
   *
   * @return array
   *   Archive digest, geometry hashes keyed by name and optional manifest.
   *
   * @throws \RuntimeException
   *   If any member, scan or checksum fails.
   */
  public static function inspect(string $path, callable $scan, ?string $expectedDigest = NULL, array $profiles = []): array {
    $size = self::size($path, self::MAX_BYTES);
    $deadline = hrtime(TRUE) + 120000000000;
    $handles = [];
    $zip = new \ZipArchive();
    $opened = FALSE;
    try {
      $source = self::stage(fopen($path, 'rb'), $size, $deadline, $handles);
      $digest = hash_file('sha256', $source);
      if (!$digest || ($expectedDigest !== NULL && !hash_equals($expectedDigest, $digest))) {
        throw new \RuntimeException('The package changed. Preview it again.');
      }
      self::scan($scan, $source, $digest, $deadline);
      // Only a server-installed profile can recognize a reviewed source ZIP.
      // Never trust an uploaded filename or manifest to opt into this mode.
      $original = NULL;
      foreach ($profiles as $profile) {
        if (isset($profile['source_archives'][$digest])) {
          $original = $profile['source_archives'][$digest];
          break;
        }
      }
      $opened = self::open($zip, $source, $size, $original ? 256 : self::MAX_ENTRIES);
      if ($original) {
        return self::original($zip, $original, $digest, $scan, $deadline, $handles);
      }
      $files = [];
      $manifest = NULL;
      $triangles = 1000000;
      $members = self::members($zip, self::MAX_EXPANDED);
      foreach ($members as $name => $info) {
        $file = self::stage($zip->getStream($name), $info['size'], $deadline, $handles);
        $hash = hash_file('sha256', $file);
        if (!$hash || hash_file('crc32b', $file) !== sprintf('%08x', $info['crc'])) {
          throw new \RuntimeException('A package member failed its checksum.');
        }
        self::checkContent($file);
        self::scan($scan, $file, $hash, $deadline);
        if ($name === 'scene.json') {
          $data = file_get_contents($file);
          $manifest = $data ? json_decode($data, TRUE, 32) : NULL;
          if (!is_array($manifest) || !str_starts_with(ltrim($data), '{')) {
            throw new \RuntimeException('Use a JSON object for scene.json.');
          }
        }
        elseif (!self::supported($name)) {
          self::companion($file, $name);
        }
        else {
          $triangles -= self::geometry($file, $name);
          if ($triangles < 0) {
            throw new \RuntimeException('Use at most one million triangles across all parts.');
          }
          $files[$name] = $hash;
        }
        fclose(array_pop($handles));
      }
      if (hrtime(TRUE) > $deadline) {
        throw new \RuntimeException('Scene inspection timed out. Reduce the model size.');
      }
      if (!$files) {
        throw new \RuntimeException('Include at least one OBJ or STL surface.');
      }
      if (count($files) > 95) {
        throw new \RuntimeException('Use up to 95 parts so there is room for the scene settings.');
      }
      return [
        'digest' => $digest,
        'files' => $files,
        'manifest' => $manifest,
        'review' => SceneReview::inspect($zip, array_keys($files)),
        'inventory' => [
          'prefix' => '',
          'entries' => $zip->numFiles,
          'members' => count($members),
        ],
      ];
    }
    finally {
      if ($opened) {
        $zip->close();
      }
      foreach ($handles as $handle) {
        fclose($handle);
      }
    }
  }

  /**
   * Accounts for the entire reviewed original and exposes only approved meshes.
   */
  private static function original(\ZipArchive $zip, array $spec, string $digest, callable $scan, int $deadline, array &$handles): array {
    $prefix = $spec['prefix'] ?? '';
    $expected = $spec['files'] ?? [];
    if ($zip->numFiles !== ($spec['entries'] ?? 0) || !$expected || count($expected) > 95
      || !is_string($prefix) || ($prefix !== '' && !str_ends_with($prefix, '/'))) {
      throw new \RuntimeException('Check the installed source inventory.');
    }
    $files = [];
    $triangles = 1000000;
    $members = self::members($zip, self::MAX_EXPANDED, TRUE);
    foreach ($members as $name => $info) {
      $name = (string) $name;
      $relative = substr($name, strlen($prefix));
      $render = str_starts_with($name, $prefix) && isset($expected[$relative]);
      if (!$info['size']) {
        if ($render || $info['crc'] !== 0) {
          throw new \RuntimeException('An expected part is empty or corrupt.');
        }
        continue;
      }
      $file = self::stage($zip->getStream($name), $info['size'], $deadline, $handles);
      $hash = hash_file('sha256', $file);
      if (!$hash || hash_file('crc32b', $file) !== sprintf('%08x', $info['crc'])) {
        throw new \RuntimeException('A source file failed its checksum.');
      }
      self::scan($scan, $file, $hash, $deadline);
      if (!$render && self::supported($name)) {
        throw new \RuntimeException('The installed inventory must identify every nonempty mesh.');
      }
      if ($render) {
        if (!self::supported($relative) || $expected[$relative] !== [$info['size'], $hash]) {
          throw new \RuntimeException('A part does not match the installed inventory.');
        }
        self::checkContent($file);
        $triangles -= self::geometry($file, $relative);
        if ($triangles < 0) {
          throw new \RuntimeException('Use at most one million triangles across all parts.');
        }
        $files[$relative] = $hash;
      }
      fclose(array_pop($handles));
    }
    if (count($files) !== count($expected) || hrtime(TRUE) > $deadline) {
      throw new \RuntimeException('The source inventory is incomplete or the scan timed out.');
    }
    return [
      'digest' => $digest,
      'files' => array_replace($expected, $files),
      'manifest' => NULL,
      'review' => SceneReview::inspect($zip, array_keys($files), $prefix),
      'original' => [
        'prefix' => $prefix,
        'entries' => $zip->numFiles,
        'members' => count($members),
      ],
    ];
  }

  /**
   * Writes selected geometry to a new private package for inspection.
   *
   * Sources map relative names to authorized local files or pairs of an
   * inspected archive path and the exact member name. Use a new or empty
   * destination in a trusted private directory. Always inspect the result
   * with current scanner policy before serving or saving it.
   */
  public static function pack(string $destination, array $sources, array $manifest): void {
    $json = json_encode((object) $manifest, JSON_UNESCAPED_SLASHES, 32);
    if (!$sources || count($sources) >= self::MAX_ENTRIES || !$json || strlen($json) > self::MAX_METADATA) {
      throw new \RuntimeException('Provide up to 95 surfaces and at most 1 MiB of scene settings.');
    }
    if (!self::absolute($destination) || is_link($destination)
      || (file_exists($destination) && (!is_file($destination) || filesize($destination) !== 0))) {
      throw new \RuntimeException('Choose an empty local file for the package.');
    }
    $deadline = hrtime(TRUE) + 120000000000;
    $handles = [];
    $zip = new \ZipArchive();
    $seen = $directories = [];
    $remaining = self::MAX_EXPANDED - strlen($json);
    self::checkName('scene.json', FALSE, $seen, $directories);
    if ($zip->open($destination, \ZipArchive::OVERWRITE | \ZipArchive::CREATE) !== TRUE) {
      throw new \RuntimeException('Cannot create the private package.');
    }
    try {
      foreach ($sources as $name => $source) {
        if (!is_string($name) || !self::supported($name)) {
          throw new \RuntimeException('Choose OBJ or STL files.');
        }
        self::checkName(strtolower($name), FALSE, $seen, $directories);
        if (is_array($source)) {
          if (!array_is_list($source) || count($source) !== 2 || !is_string($source[0]) || !is_string($source[1])) {
            throw new \RuntimeException('Invalid package selection.');
          }
          [$archive, $entry] = $source;
          $input = new \ZipArchive();
          self::open($input, $archive, self::size($archive, self::MAX_BYTES));
          try {
            $info = self::members($input, self::MAX_EXPANDED)[$entry] ?? NULL;
            if (!$info || $entry === 'scene.json' || $info['size'] > $remaining) {
              throw new \RuntimeException('Choose an available part within the package limit.');
            }
            $size = $info['size'];
            $file = self::stage($input->getStream($entry), $size, $deadline, $handles);
            if (hash_file('crc32b', $file) !== sprintf('%08x', $info['crc'])) {
              throw new \RuntimeException('A source member failed its checksum.');
            }
          }
          finally {
            $input->close();
          }
        }
        else {
          $size = self::size($source, $remaining);
          $file = self::stage(fopen($source, 'rb'), $size, $deadline, $handles);
        }
        $remaining -= $size;
        if (!$zip->addFile($file, $name)) {
          throw new \RuntimeException('Cannot add a part to the scene.');
        }
      }
      if (!$zip->addFromString('scene.json', $json) || !$zip->close()) {
        throw new \RuntimeException('Cannot complete the scene.');
      }
      clearstatcache(TRUE, $destination);
      self::size($destination, self::MAX_BYTES);
      if (!chmod($destination, 0600)) {
        throw new \RuntimeException('Cannot secure the private package.');
      }
    }
    catch (\Throwable $error) {
      unset($zip);
      if (is_file($destination)) {
        unlink($destination);
      }
      throw $error;
    }
    finally {
      foreach ($handles as $handle) {
        fclose($handle);
      }
    }
  }

  /**
   * Excludes stream wrappers and relative paths.
   */
  private static function absolute(string $path): bool {
    return !str_contains($path, "\0") && (str_starts_with($path, '/') || preg_match('/^[a-z]:[\\\\\/]/i', $path));
  }

  /**
   * Resolves a bounded local regular file.
   */
  private static function size(string $path, int $limit): int {
    if (!self::absolute($path) || is_link($path) || !is_file($path) || !is_readable($path)
      || !($size = filesize($path)) || $size > $limit) {
      throw new \RuntimeException('Choose a nonempty local file within the size limit.');
    }
    return $size;
  }

  /**
   * Enforces scanner outcome, snapshot integrity and the shared deadline.
   */
  private static function scan(callable $scan, string $path, string $digest, int $deadline): void {
    if (hrtime(TRUE) > $deadline || !in_array($scan($path), [TRUE, NULL], TRUE)
      || hrtime(TRUE) > $deadline || hash_file('sha256', $path) !== $digest) {
      throw new \RuntimeException('Inspection failed or timed out. No files were accepted.');
    }
  }

  /**
   * Requires consistent local and central ZIP metadata.
   */
  private static function open(\ZipArchive $zip, string $path, int $size, int $limit = self::MAX_ENTRIES): bool {
    if ($size < 22) {
      throw new \RuntimeException('Use a complete ZIP package.');
    }
    $count = self::entryCount($path, $size, $limit);
    if ($zip->open($path, \ZipArchive::CHECKCONS | \ZipArchive::RDONLY) !== TRUE || $zip->numFiles !== $count) {
      throw new \RuntimeException('The ZIP directory is inconsistent.');
    }
    return TRUE;
  }

  /**
   * Checks private companions. The viewer never loads or interprets them.
   */
  private static function companion(string $path, string $name): void {
    $type = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($type === 'mtl') {
      if (filesize($path) > self::MAX_METADATA || !preg_match('/\A[\x20-\x7e\r\n\t]+\z/D', file_get_contents($path))) {
        throw new \RuntimeException('Use plain text material files of up to 1 MiB.');
      }
      return;
    }
    $info = @getimagesize($path);
    if (!$info || $info[2] !== ($type === 'png' ? IMAGETYPE_PNG : IMAGETYPE_JPEG)) {
      throw new \RuntimeException('Check the format and extension of each PNG or JPEG companion.');
    }
  }

  /**
   * Limits file members to supported geometry.
   */
  private static function supported(string $name): bool {
    return preg_match('/^[^.]+\.(obj|stl)$/Di', basename($name)) === 1;
  }

  /**
   * Caps directory allocation before libzip parses the archive.
   *
   * Only single-disk classic ZIPs without archive comments are supported.
   */
  private static function entryCount(string $source, int $size, int $limit): int {
    $end = file_get_contents($source, FALSE, NULL, -22);
    if (!$end || !str_starts_with($end, "PK\x05\x06")) {
      throw new \RuntimeException('Use a standard ZIP without an archive comment.');
    }
    $info = unpack('vdisk/vstart/vlocal/vcount/Vlength/Voffset/vcomment', $end, 4);
    if (!$info || $info['disk'] || $info['start'] || $info['comment']
      || !$info['count'] || $info['count'] === 65535 || $info['local'] !== $info['count']
      || $info['offset'] + $info['length'] !== $size - 22
      || file_get_contents($source, FALSE, NULL, 0, 4) !== "PK\x03\x04") {
      throw new \RuntimeException('Create a single standard ZIP without ZIP64 or split volumes.');
    }
    if ($info['count'] > $limit) {
      throw new EntryLimitException($info['count'], $limit);
    }
    if ($info['length'] > 65536) {
      throw new \RuntimeException('The ZIP directory is too large. Shorten folder and file names.');
    }
    return $info['count'];
  }

  /**
   * Checks every advertised size, path and type before expanding any member.
   */
  private static function members(\ZipArchive $zip, int $remaining, bool $original = FALSE): array {
    $files = [];
    $seen = [];
    $directories = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $info = $zip->statIndex($i);
      $name = $info['name'] ?? '';
      $directory = str_ends_with($name, '/');
      $key = strtolower($directory ? substr($name, 0, -1) : $name);
      if ($name !== $zip->getNameIndex($i, \ZipArchive::FL_ENC_RAW)) {
        throw new \RuntimeException('Use unambiguous file names.');
      }
      self::checkName($key, $directory, $seen, $directories);
      if (!$zip->getExternalAttributesIndex($i, $system, $attributes)
        || !in_array(($attributes >> 16) & 0170000, [0, $directory ? 0040000 : 0100000], TRUE)
        || ($attributes & 0x400) || ($info['encryption_method'] ?? -1) !== \ZipArchive::EM_NONE
        || !in_array($info['comp_method'], [\ZipArchive::CM_STORE, \ZipArchive::CM_DEFLATE], TRUE)) {
        throw new \RuntimeException('Only unencrypted regular files and directories are supported.');
      }
      if ($directory) {
        if ($info['size'] !== 0) {
          throw new \RuntimeException('Directories cannot contain file data.');
        }
        continue;
      }
      if ($original) {
        if (!$info['size']) {
          $files[$name] = $info;
          continue;
        }
      }
      elseif ($name === 'scene.json') {
        if ($info['size'] > self::MAX_METADATA) {
          throw new \RuntimeException('Use at most 1 MiB of scene settings.');
        }
      }
      elseif (!self::supported($name) && !preg_match('/^[^.]+\.(mtl|png|jpe?g)$/Di', basename($name))) {
        throw new \RuntimeException('Include OBJ or STL parts, optional MTL, PNG or JPEG files and optional scene.json.');
      }
      if ($info['size'] < 1 || $info['size'] > $remaining || $info['comp_size'] < 1
        || $info['size'] > self::MAX_RATIO * $info['comp_size']) {
        throw new \RuntimeException('A member is empty, too large or too highly compressed.');
      }
      $remaining -= $info['size'];
      $files[$name] = $info;
    }
    if (!$files) {
      throw new \RuntimeException('Include at least one data file.');
    }
    return $files;
  }

  /**
   * Rejects aliases, traversal and file-directory collisions in either order.
   */
  private static function checkName(string $key, bool $directory, array &$seen, array &$directories): void {
    $parts = explode('/', $key);
    if (strlen($key) > 240 || count($parts) > 8 || isset($seen[$key]) || (!$directory && isset($directories[$key]))) {
      throw new \RuntimeException('Choose unique relative names with at most eight path components.');
    }
    $prefix = '';
    foreach ($parts as $part) {
      if (!preg_match('/^[a-z0-9_][a-z0-9_ .-]*$/D', $part) || rtrim($part, '. ') !== $part
        || preg_match('/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\.|$)/D', $part)) {
        throw new \RuntimeException('Remove unsafe names from the package.');
      }
      if ($prefix !== '') {
        if (($seen[$prefix] ?? NULL) === FALSE) {
          throw new \RuntimeException('A file and directory share a name.');
        }
        $directories[$prefix] = TRUE;
      }
      $prefix = $prefix === '' ? $part : "$prefix/$part";
    }
    $seen[$key] = $directory;
  }

  /**
   * Rejects common containers and active content renamed as data.
   *
   * The consumer must still validate the full format and all references.
   */
  private static function checkContent(string $path): void {
    $head = file_get_contents($path, FALSE, NULL, 0, 4096);
    if ($head === FALSE || preg_match('/^(PK\x03\x04|PK\x05\x06|PK\x07\x08|Rar!|7z\xbc\xaf|BZh|\x1f\x8b|\xfd7zXZ|\x7fELF|MZ|#!)/', $head)
      || substr($head, 257, 5) === 'ustar'
      || preg_match('/<(\?php|\?=|script\b|!doctype\s+html|html\b|svg\b)/i', $head)) {
      throw new \RuntimeException('Remove nested archives and executable content.');
    }
  }

  /**
   * Stages precisely the declared bytes under a random private name.
   */
  private static function stage(mixed $input, int $size, int $deadline, array &$handles): string {
    if (!is_resource($input)) {
      throw new \RuntimeException('Cannot read the package.');
    }
    try {
      $output = tmpfile();
      if (!$output) {
        throw new \RuntimeException('Temporary storage is unavailable.');
      }
      $handles[] = $output;
      $path = realpath(stream_get_meta_data($output)['uri']);
      if (!$path || (defined('DRUPAL_ROOT') && str_starts_with($path, DRUPAL_ROOT . '/')) || !chmod($path, 0600)) {
        throw new \RuntimeException('Use private temporary storage outside the web root.');
      }
      while (!feof($input)) {
        $chunk = fread($input, min(65536, $size + 1));
        if ($chunk === FALSE || ($chunk === '' && !feof($input)) || strlen($chunk) > $size
          || hrtime(TRUE) > $deadline || fwrite($output, $chunk) !== strlen($chunk)) {
          throw new \RuntimeException('The stream exceeded its size or time limit.');
        }
        $size -= strlen($chunk);
      }
      if ($size !== 0 || !fflush($output) || !chmod($path, 0400)) {
        throw new \RuntimeException('The package could not be staged completely.');
      }
      return $path;
    }
    finally {
      fclose($input);
    }
  }

  /**
   * Inspects complete surfaces at the precision used by the renderer.
   */
  private static function geometry(string $file, string $name): int {
    $input = fopen($file, 'rb');
    if (!$input) {
      throw new \RuntimeException('Cannot read the selected surface.');
    }
    try {
      if (str_ends_with(strtolower($name), '.stl')) {
        return Mesh::inspect($input, 'stl');
      }
      return self::polygonMesh($input);
    }
    catch (\RuntimeException $error) {
      throw new \RuntimeException(sprintf('Check the geometry in %s. %s', $name, $error->getMessage()), 0, $error);
    }
    finally {
      fclose($input);
    }
  }

  /**
   * Accepts positive indexed OBJ polygons with optional UVs and normals.
   *
   * Material names are inert labels. The renderer must never resolve them.
   * Fan triangulation matches the local OBJ loader.
   */
  private static function polygonMesh(mixed $input): int {
    $vertices = '';
    $counts = ['v' => 0, 'vn' => 0, 'vt' => 0];
    $groups = 0;
    $triangles = 0;
    while (($line = fgets($input, 4098)) !== FALSE) {
      if (strlen($line) > 4096 || preg_match('/[^\x20-\x7e\t\r\n]|\r(?!\n?$)|[<\\\\]/D', $line)) {
        throw new \RuntimeException('Use plain OBJ text with one record per line.');
      }
      $line = trim($line);
      if ($line === '' || str_starts_with($line, '#')) {
        continue;
      }
      if (preg_match('/^(?:mtllib (?:[a-zA-Z0-9_][a-zA-Z0-9_ .-]*\/){0,7}[a-zA-Z0-9_][a-zA-Z0-9_ -]*\.(?i:mtl)|(?:usemtl|g|o) [a-zA-Z0-9_ .:-]+|s (?:on|off|[0-9]+))$/D', $line)) {
        if (++$groups > 4096) {
          throw new \RuntimeException('Reduce the number of object groups and materials.');
        }
        continue;
      }
      $record = preg_split('/[ \t]+/', $line);
      $type = array_shift($record);
      if (isset($counts[$type])) {
        if (++$counts[$type] > 1000000 || count($record) !== ($type === 'vt' ? 2 : 3)) {
          throw new \RuntimeException('Use valid positions, UV pairs and normals within the mesh limit.');
        }
        foreach ($record as $value) {
          if (!is_numeric($value) || abs((float) $value) > 3.4028234e38) {
            throw new \RuntimeException('Use finite coordinates.');
          }
        }
        if ($type === 'v') {
          $vertices .= pack('g3', ...$record);
        }
        continue;
      }
      if ($type !== 'f' || count($record) < 3 || count($record) > 64) {
        throw new \RuntimeException('Use OBJ surfaces with 3 to 64 vertices per face.');
      }
      $points = [];
      $format = NULL;
      foreach ($record as $corner) {
        if (!preg_match('/^([1-9][0-9]{0,6})(?:\/([1-9][0-9]{0,6})?(?:\/([1-9][0-9]{0,6}))?)?$/D', $corner, $index)
          || str_ends_with($corner, '/') || $index[1] > $counts['v']
          || (int) ($index[2] ?? 0) > $counts['vt'] || (int) ($index[3] ?? 0) > $counts['vn']) {
          throw new \RuntimeException('Check face indices against the preceding vertices, UVs and normals.');
        }
        $layout = [!empty($index[2]), isset($index[3])];
        if ($format !== NULL && $format !== $layout) {
          throw new \RuntimeException('Use consistent UV and normal indices on each face.');
        }
        $format = $layout;
        $points[] = array_values(unpack('g3', $vertices, ((int) $index[1] - 1) * 12));
      }
      for ($i = 2; $i < count($points); $i++) {
        Mesh::triangle($points[0], $points[$i - 1], $points[$i]);
        if (++$triangles > 1000000) {
          throw new \RuntimeException('Use at most one million triangles.');
        }
      }
    }
    if (!feof($input) || !$triangles) {
      throw new \RuntimeException('Include a complete OBJ surface.');
    }
    return $triangles;
  }

}
