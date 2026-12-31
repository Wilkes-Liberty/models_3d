/**
 * @file
 * Shared deformation, material and undo tools for local scene viewers.
 */
/**
 * @param {object} Drupal
 *   Drupal behavior namespace.
 */
((Drupal) => {
  Drupal.models3d = Drupal.models3d || {};

  function history(limit = 21) {
    const entries = [];
    let cursor = -1;
    return {
      get current() {
        return entries[cursor];
      },
      can(step) {
        return cursor + step >= 0 && cursor + step < entries.length;
      },
      move(step) {
        if (!this.can(step)) return undefined;
        cursor += step;
        return this.current;
      },
      push(snapshot) {
        entries.splice(cursor + 1);
        entries.push(snapshot);
        if (entries.length > limit) entries.shift();
        cursor = entries.length - 1;
      },
      clear() {
        entries.length = 0;
        cursor = -1;
      },
    };
  }

  function setOpacity(mesh, opacity) {
    if (!mesh) return;
    const translucent = opacity < 1;
    mesh.renderOrder = translucent ? 1 : 0;
    mesh.material.transparent = translucent;
    mesh.material.depthWrite = !translucent;
    mesh.material.opacity = opacity;
    mesh.material.needsUpdate = true;
  }

  function makeGeometry(THREE) {
    function getFfdTriangles(geometry) {
      const position = geometry.getAttribute('position');
      const index = geometry.getIndex();
      const trianglesByVertex = Array.from(
        { length: position.count },
        () => [],
      );
      for (
        let face = 0;
        face < (index ? index.count : position.count) / 3;
        face += 1
      ) {
        const offset = face * 3;
        const vertexIndices = [0, 1, 2].map((corner) => {
          const vertexIndex = index
            ? index.getX(offset + corner)
            : offset + corner;
          return vertexIndex;
        });
        const { Vector3 } = THREE;
        const vertices = vertexIndices.map((vertexIndex) =>
          new Vector3().fromBufferAttribute(position, vertexIndex),
        );
        trianglesByVertex[vertexIndices[0]].push([
          vertices[0],
          vertices[1],
          vertices[2],
        ]);
        trianglesByVertex[vertexIndices[1]].push([
          vertices[1],
          vertices[2],
          vertices[0],
        ]);
        trianglesByVertex[vertexIndices[2]].push([
          vertices[2],
          vertices[0],
          vertices[1],
        ]);
      }
      return trianglesByVertex;
    }

    function calculateFfdWeight(vertex, boundaryVertex, triangles) {
      let weight = 0;
      triangles.forEach((triangle) => {
        const vectors = triangle.map((point) =>
          point.clone().sub(vertex).normalize(),
        );
        const angle = (first, second) =>
          Math.acos(THREE.MathUtils.clamp(first.dot(second), -1, 1));
        const a = angle(vectors[1], vectors[2]);
        const b = angle(vectors[0], vectors[1]);
        const c = angle(vectors[2], vectors[0]);
        const cross01 = vectors[0].clone().cross(vectors[1]);
        const normal = vectors[1].clone().cross(vectors[2]).normalize();
        const cross20 = vectors[2].clone().cross(vectors[0]);
        weight +=
          (a +
            (cross01.dot(normal) * b) / Math.max(cross01.length(), 1e-8) +
            (cross20.dot(normal) * c) / Math.max(cross20.length(), 1e-8)) /
          Math.max(vectors[0].dot(normal) * 2, 1e-8);
      });
      return weight / Math.max(vertex.distanceTo(boundaryVertex), 1e-8);
    }

    async function prepare(mesh, center, size, lattice, cancelled) {
      const bindings = [];
      mesh.updateWorldMatrix(true, false);
      const trianglesByVertex = getFfdTriangles(lattice);
      const latticeVertices = [];
      for (
        let index = 0;
        index < lattice.getAttribute('position').count;
        index += 1
      ) {
        latticeVertices.push(
          new THREE.Vector3().fromBufferAttribute(
            lattice.getAttribute('position'),
            index,
          ),
        );
      }
      const position = mesh.geometry.getAttribute('position');
      const box = new THREE.Box3().setFromCenterAndSize(center, size);
      for (let index = 0; index < position.count; index += 1) {
        if (cancelled()) return [];
        const originalWorld = mesh.localToWorld(
          new THREE.Vector3().fromBufferAttribute(position, index),
        );
        if (!box.containsPoint(originalWorld)) {
          bindings.push(null);
        } else {
          const weights = latticeVertices.map((boundaryVertex, boundaryIndex) =>
            calculateFfdWeight(
              originalWorld,
              boundaryVertex,
              trianglesByVertex[boundaryIndex],
            ),
          );
          const sum = weights.reduce((total, value) => total + value, 0);
          bindings.push({
            vertexIndex: index,
            weights: weights.map((value) => value / Math.max(sum, 1e-8)),
          });
        }
        if (index % 100 === 99) {
          // Yield between batches so pointer and keyboard input stay responsive.
          // eslint-disable-next-line no-await-in-loop
          await new Promise((resolve) => {
            setTimeout(resolve, 0);
          });
        }
      }
      return bindings;
    }

    // Use the same interpolation for surfaces and the eight corners of a box.
    function blend(target, points, weights) {
      target.set(0, 0, 0);
      for (let j = 0; j < weights.length; j += 1) {
        target.addScaledVector(points[j], weights[j]);
      }
      return target;
    }

    function refresh(geometry) {
      geometry.getAttribute('position').needsUpdate = true;
      geometry.computeVertexNormals();
      geometry.computeBoundingBox();
      geometry.computeBoundingSphere();
    }

    function deform(mesh, bindings, controls) {
      const points = controls.map((point) =>
        point.getWorldPosition(new THREE.Vector3()),
      );
      const v = new THREE.Vector3();
      const inverse = mesh.matrixWorld.clone().invert();
      bindings.forEach((data) => {
        if (!data) return;
        blend(v, points, data.weights).applyMatrix4(inverse);
        mesh.geometry
          .getAttribute('position')
          .setXYZ(data.vertexIndex, v.x, v.y, v.z);
      });
      refresh(mesh.geometry);
    }

    // Ordinary assemblies can have multiple meshes per file. Interpolate
    // corner displacements in part space, always from the original surface.
    // Keeping only the base coordinates bounds memory independently of edit count.
    function boxEditor(object) {
      const meshes = [];
      const bounds = new THREE.Box3();
      object.updateWorldMatrix(true, true);
      const inverse = object.matrixWorld.clone().invert();
      object.traverse((node) => {
        if (!node.isMesh) return;
        const { geometry } = node;
        const matrix = inverse.clone().multiply(node.matrixWorld);
        geometry.computeBoundingBox();
        bounds.union(geometry.boundingBox.clone().applyMatrix4(matrix));
        meshes.push({
          geometry,
          matrix,
          local: matrix.clone().invert(),
          base: geometry.getAttribute('position').array.slice(),
          normals: geometry.getAttribute('normal')?.array.slice(),
        });
      });
      if (bounds.isEmpty()) return null;
      const size = bounds.getSize(new THREE.Vector3());
      const unit = Math.max(size.x, size.y, size.z);
      if (!Number.isFinite(unit) || unit <= 0) return null;
      const corners = Array.from(
        { length: 8 },
        (_, j) =>
          new THREE.Vector3(
            j % 2 ? bounds.max.x : bounds.min.x,
            j % 4 >= 2 ? bounds.max.y : bounds.min.y,
            j >= 4 ? bounds.max.z : bounds.min.z,
          ),
      );
      function apply(offsets) {
        const zero = offsets.every((v) => v.lengthSq() === 0);
        const weights = new Float64Array(8);
        const v = new THREE.Vector3();
        const delta = new THREE.Vector3();
        const displayed = new THREE.Box3();
        meshes.forEach(({ geometry, base, matrix, local, normals }) => {
          const attr = geometry.getAttribute('position');
          if (zero) attr.array.set(base);
          else {
            for (let k = 0; k < attr.count; k += 1) {
              v.fromArray(base, 3 * k).applyMatrix4(matrix);
              const x = size.x ? (v.x - bounds.min.x) / size.x : 0.5;
              const y = size.y ? (v.y - bounds.min.y) / size.y : 0.5;
              const z = size.z ? (v.z - bounds.min.z) / size.z : 0.5;
              for (let j = 0; j < 8; j += 1)
                weights[j] =
                  (j % 2 ? x : 1 - x) *
                  (j % 4 >= 2 ? y : 1 - y) *
                  (j >= 4 ? z : 1 - z);
              v.add(blend(delta, offsets, weights)).applyMatrix4(local);
              attr.setXYZ(k, v.x, v.y, v.z);
            }
          }
          refresh(geometry);
          displayed.union(geometry.boundingBox.clone().applyMatrix4(matrix));
          if (zero && normals) {
            const normal = geometry.getAttribute('normal');
            normal.array.set(normals);
            normal.needsUpdate = true;
          }
        });
        return displayed;
      }
      return { corners, unit, apply };
    }

    return { prepare, deform, boxEditor, refresh };
  }

  Drupal.models3d.interactions = { makeGeometry, history, setOpacity };
})(Drupal);
