# Testing the HTTP preview with a core pull-request artifact

The plugin serves the opaque preview, but only an editor build that speaks the snapshot contract will use it — an older one ignores the injected `previewSnapshot` block and stays on the filtered preview. Before merging or releasing an editor upgrade, test this branch against one reproducible static-editor artifact built from the target eXeLearning core commit.

## Build the canonical editor artifact

From the eXeLearning core checkout:

```bash
make bundle
make build-static
```

The resulting static distribution must contain all of the following:

```text
public/app/workarea/interface/elements/preview/HttpPreviewProvider.js
public/app/workarea/interface/elements/preview/StaticServiceWorkerPreviewProvider.js
public/bundles/preview-fixed-resources.json
```

It must not contain `SrcdocPreviewProvider.js` or `srcdocInliner.js`.

Archive the complete static distribution once and record its SHA-256. Every host integration test should consume the same archive rather than building a different editor copy.

## Install it for a Moodle integration test

Install the archive through the normal embedded-editor installer, or replace the development copy under `dist/static/`. Do not commit the generated distribution to this repository.

Open an activity editor and verify the browser network sequence:

1. `POST editor/preview_session.php?cmid=...&sesskey=...` carries the whole project as
   one ZIP (multipart field `snapshot`) and returns `{"success":true,"previewId":"..."}`.
2. The iframe loads `preview.php/{previewId}/index.html`.
3. The iframe sandbox omits `allow-same-origin`.
4. Scriptable responses include the sandbox CSP.
5. Editing a page posts the whole project again, now with `previewId`: the snapshot is
   replaced in place and the capability URL stays the same.
6. Closing the editor (`DELETE ...&previewId=...`) removes the snapshot; so does the
   sweep, once it has gone 30 minutes without a request.

The test should also cover external media, page navigation, a large ranged asset, a file whose name has a `#`, a `%` or a `?` in it, session expiry, and recreation after a serving `404`.

## Playground policy

A php-wasm Service Worker cannot back an opaque iframe. Moodle Playground therefore omits `previewSnapshot` and fails closed by default.

A development blueprint may deliberately enable the same-origin compatibility transport only with both fields:

```jsonc
{
  "previewTransport": "static-service-worker",
  "allowUnsafeEmbeddedPreview": true
}
```

`previewTransport` alone is rejected. This setting must never be exposed as a Moodle administration option or enabled in production. The core editor displays a visible warning because this mode is not a security sandbox.

## Merge evidence

Record in the PR:

- the core commit SHA;
- the static archive SHA-256;
- Moodle, PHP and database versions;
- the browser used;
- the preview management and serving requests observed;
- confirmation that the iframe is opaque.
