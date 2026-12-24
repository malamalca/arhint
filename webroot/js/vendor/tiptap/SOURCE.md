# Tiptap

Local browser bundle and entry point from Elaborat5, MIT license.
The shared editor uses `window.TiptapBundle`. No CDN or build step is
required at runtime.

To rebuild, copy `entry.js` into an empty working directory and run

```sh
npm init -y
npm install @tiptap/core@2.27.2 @tiptap/pm@2.27.2 @tiptap/starter-kit@2.27.2 \
    @tiptap/extension-underline@2.27.2 @tiptap/extension-link@2.27.2 \
    @tiptap/extension-table@2.27.2 @tiptap/extension-table-row@2.27.2 \
    @tiptap/extension-table-cell@2.27.2 @tiptap/extension-table-header@2.27.2 esbuild@0.28.1
npx esbuild entry.js --bundle --format=iife --minify --legal-comments=none --outfile=tiptap.bundle.min.js
```

Copy the resulting `tiptap.bundle.min.js` back here.
