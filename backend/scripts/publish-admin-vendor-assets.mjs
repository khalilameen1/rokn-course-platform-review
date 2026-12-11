import { coursePickerAssets } from './course-picker-assets.mjs';
import { build } from 'esbuild';
import { copyFileSync, mkdirSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const select2Source = resolve(root, 'node_modules/legacy-select2/dist');
const select2Target = resolve(root, 'public/admin/assets/js/vendor/select2');
const sortableSource = resolve(root, 'node_modules/sortablejs/Sortable.min.js');
const sortableTarget = resolve(root, 'public/admin/assets/js/vendor/sortablejs/Sortable.min.js');

mkdirSync(select2Target, { recursive: true });
copyFileSync(resolve(select2Source, 'css/select2.min.css'), resolve(select2Target, 'select2.min.css'));
copyFileSync(resolve(select2Source, 'js/select2.min.js'), resolve(select2Target, 'select2.min.js'));
mkdirSync(dirname(sortableTarget), { recursive: true });
copyFileSync(sortableSource, sortableTarget);

console.log('Published Select2 and SortableJS assets.');

copyFileSync(resolve(root, 'node_modules/filepond/dist/filepond.min.css'), resolve(root, coursePickerAssets.stylesheet));
copyFileSync(
    resolve(root, 'node_modules/filepond-plugin-image-preview/dist/filepond-plugin-image-preview.min.css'),
    resolve(root, coursePickerAssets.previewStylesheet),
);
await build({
    entryPoints: [resolve(root, 'resources/js/admin/attachment-picker.js')],
    bundle: true, minify: true, platform: 'browser', target: 'es2020',
    legalComments: 'none', outfile: resolve(root, coursePickerAssets.bundle),
});

await build({
    entryPoints: [resolve(root, 'node_modules/focus-trap/dist/focus-trap.esm.js')],
    bundle: true, minify: true, platform: 'browser', target: 'es2020',
    format: 'iife', globalName: 'focusTrap', legalComments: 'inline',
    outfile: resolve(root, 'public/admin/assets/js/vendor/focus-trap.js'),
});

await build({
    entryPoints: [resolve(root, 'resources/js/admin/identity-theme.js')],
    bundle: true, minify: true, platform: 'browser', target: 'es2020',
    legalComments: 'inline', outfile: resolve(root, 'public/admin/assets/js/admin-identity-theme.js'),
});

for (const entry of ['request', 'course-studio-reel-queue', 'course-studio-bunny-upload-records', 'course-studio-bunny-upload-transfer']) {
    await build({
        entryPoints: [resolve(root, `resources/js/admin/${entry}.js`)],
        bundle: true, minify: true, platform: 'browser', target: 'es2020',
        legalComments: 'inline', outfile: resolve(root, `public/admin/assets/js/${entry}.js`),
    });
}

await build({
    entryPoints: [resolve(root, 'resources/js/portfolio-gallery.js')],
    bundle: true, minify: true, platform: 'browser', target: 'es2020',
    legalComments: 'inline', outfile: resolve(root, 'public/js/portfolio-gallery.js'),
});
