# 3D Model Generation

This optional [3D Models](https://www.drupal.org/project/models_3d) submodule
lets a viewer request a generated STL surface. The site operator selects a
compatible service. A site administrator enables requests and grants access.
Opening a model does not submit measurements.

The module requires 3D Models on Drupal 10.3 or later in the 10.x series, or
Drupal 11. [3D Interactions](../models_3d_interactions/README.md) can use this service.
It remains possible to inspect and edit a supported scene without generation.

## Before enabling requests

Confirm that the service accepts the protocol below and that you can send it
measurements. Review its costs, logs and retention policy. Both protocols put
height and weight in the upstream request URL. Limit access to network and
service logs and arrange for query strings to be redacted. Use synthetic
measurements for testing. Avoid sending information that identifies a person.

1. Enable **3D Model Generation** under Extend. Generation starts off.
2. In the deployment's `settings.php`, set one service and an exact list of
   permitted base URLs. The example host is reserved for documentation.

   ```php
   $settings['models_3d_generation'] = [
     'endpoint' => 'https://models.example.org/api/',
     'allowed_endpoints' => ['https://models.example.org/api/'],
     'protocol' => 'proxy',
   ];
   ```

   Use HTTPS, a lowercase fully qualified hostname and a trailing slash.
   Path components may contain letters, digits, hyphens and underscores.
   The module rejects IP addresses, credentials, explicit ports, query
   strings and fragments. Restrict outbound traffic to your approved
   service. Neither the browser nor uploaded content can select the host.
3. Rebuild Drupal caches. With **Administer 3D model settings**, open
   **Configuration → Media → 3D model generation**
   (`/admin/config/media/models-3d/generation`). Check the host and select
   **Allow visitors with permission to generate surfaces**. Saving this
   setting does not test connectivity. A configuration override can make
   `models_3d_generation.settings` → `enabled` read-only.
4. Under **People → Permissions**, grant **Use 3D model generation** only to
   approved roles. Granting it to anonymous visitors opens the service to
   everyone, including visitors without an account.
5. For [3D Interactions](../models_3d_interactions/PROFILES.md), an
   administrator with **Approve 3D interaction profiles** opens
   **Configuration → Media → 3D interaction profiles** and selects **Offer
   surface generation and STL export** for each approved profile. This
   controls the published interface. The service permission applies across
   the site. Editor previews never send measurements.

6. Check a compatible viewer with an authorized account and an account
   without the permission. Only the authorized account should see the
   generation controls. Revoke the permission or clear the checkbox to stop
   new requests. Existing remote jobs may continue to run.

## Service contract

The server sends HTTPS GET requests to fixed paths below the selected base.
The service must support one complete protocol. For a direct service, add
the exact resource names to the deployment settings. Each is a single,
distinct path component of up to 80 letters, digits, hyphens or underscores.
Check the names with your provider. Requests stay disabled if the mapping
is incomplete. Changing the mapping invalidates outstanding jobs.

```php
$settings['models_3d_generation']['protocol'] = 'direct';
$settings['models_3d_generation']['resources'] = [
  'create' => 'build',
  'status' => 'progress',
  'model' => 'surface',
];
```

The direct column below uses those example names. The proxy protocol has
fixed names. Neither protocol follows redirects.

| Operation | `proxy` path | `direct` path | Expected result |
| --- | --- | --- | --- |
| Start | `create?h=…&w=…` | `build?h=…&w=…` | JSON with a `sessionID` of 64 lowercase hexadecimal characters |
| Poll | `status?session=…` | `progress?id=…` | JSON with a nonempty `status` of at most 240 bytes. Return `Done` when the surface is ready. |
| Retrieve | `fetch?id=…` | `surface?id=…` | A complete binary or ASCII STL surface |

The service must return HTTP 200 with identity encoding. JSON replies may use
up to 64 KiB and models up to 128 MiB. Drupal validates the complete STL
before returning it. Failed validation or transport returns HTTP 502.
Keep status messages suitable for visitors and free of job IDs and personal
information.

## Viewer integration

Check that `models_3d_generation` is enabled before calling
`\Drupal\models_3d_generation\GenerationBridge::routes()`. An empty array
means the viewer should omit generation controls. The returned paths depend
on permissions and deployment settings. Keep the route-bearing component
uncached and include the `user.permissions` context and
`config:models_3d_generation.settings` cache tag.

Use the same browser session for all four requests. Keep requests on the
current origin and reject redirects.

- GET `token` to obtain Drupal's request token.
- POST `create` with the token in `X-CSRF-Token` and two form fields, `h` in
  meters (0.5 to 3) and `w` in kilograms (5 to 500). The JSON response
  contains a local `sessionID`.
- GET `status` with the local ID in the `id` query parameter. Poll at most
  once every two seconds and stop when the job finishes or fails.
- GET `model` with the same `id` to retrieve `model/stl`.

Drupal keeps up to four job references per session for one hour. Changing
the service or protocol prevents use of earlier jobs with the new provider.
Per client IP, Drupal allows 12 creation requests per hour, 300 status
requests per ten minutes and 12 downloads per ten minutes. Excess requests
return HTTP 429. Review trusted proxy settings if many visitors share an IP.

## Verification

The [kernel tests](tests/src/Kernel/GenerationTest.php) use mock responses for
both protocols. They cover the settings form, permission checks, rejected
requests, job isolation, quotas and invalid downloads without contacting a
service. Validate the chosen service separately before deployment.
