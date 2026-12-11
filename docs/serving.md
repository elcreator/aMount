# Serving offloaded public files

When a public rule offloads `assets/images` and the local copy is removed (`mode = move`), the browser still asks for
`/assets/images/photo.jpg`. aMount answers when the CMS is asked, so the **web server must hand missing files to the
CMS** instead of answering 404 itself. The Server tab (and `php artisan amount:server`) generates exactly what is needed
for the folders your public rules use; the *Probe* button checks that it works.

## See it in action

[![Old URL still shows a moved photo](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/14-serve-public-file.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/14-serve-public-file.mp4)

[![Old URL redirects to the bucket](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/15-serve-redirect.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/15-serve-redirect.mp4)

[![Server tab with rules and a passing check](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/16-server-tab.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/16-server-tab.mp4)

- **nginx** (`ng.inx`): static-file locations answer 404 for missing files before the CMS is asked. Include the generated
  file (`core/custom/amount/amount.nginx.conf`) in the server block **after the deny rules and before the static-files
  location**, then reload nginx:

  ```nginx
  location ~ ^/(assets/(?!cache/|backup/|export/|import/)|uploads/) {
      try_files $uri @rewrite;
      expires max;
      access_log off;
  }
  ```
- **Apache** (`.htaccess`): `RewriteRule ^(manager|assets|js|css|images|img)/.*$ - [L]` stops friendly URLs for `/assets`.
  aMount maintains a block between `# BEGIN aMount` and `# END aMount` in front of that line (and keeps a backup,
  `.htaccess.amount.bak`):

  ```apache
  RewriteCond %{REQUEST_FILENAME} !-f
  RewriteRule ^(assets/(?!cache/|backup/|export/|import/)|uploads/).+$ index.php?q=$0 [L,QSA]
  ```
- **FrankenPHP / Caddy** (Salo `Caddyfile`): nothing to change, missing paths already go to the CMS.

`php artisan amount:server nginx --write` writes the file; `--probe` tests it. Serving can be switched off with
`serve.enabled = false`; `serve.mode` chooses redirect, proxy or auto (redirect when the mount has a public URL).
