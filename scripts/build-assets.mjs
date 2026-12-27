import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import postcss from 'postcss';
import tailwindcss from 'tailwindcss';
import autoprefixer from 'autoprefixer';

const root = process.cwd();
const buildDir = path.join(root, 'public', 'build');
const assetsDir = path.join(buildDir, 'assets');

fs.mkdirSync(assetsDir, { recursive: true });

// Clean previous hashed erp-mobile-*.css files
for (const file of fs.readdirSync(assetsDir)) {
    if (/^erp-mobile-[a-f0-9]+\.css$/.test(file)) {
        fs.unlinkSync(path.join(assetsDir, file));
    }
}

function minifyCss(css) {
    return css
        .replace(/\/\*[\s\S]*?\*\//g, '')
        // Never strip whitespace around '+' or '-' so CSS calc(a + b) expressions remain valid.
        .replace(/\s*([{}:;,>~])\s*/g, '$1')
        .replace(/;}/g, '}')
        .replace(/\s+/g, ' ')
        .trim();
}

const cssInputPath = path.join(root, 'resources', 'css', 'app.css');
const cssInput = fs.readFileSync(cssInputPath, 'utf8');

const result = await postcss([
    tailwindcss(path.join(root, 'tailwind.config.js')),
    autoprefixer(),
]).process(cssInput, { from: cssInputPath });

const minifiedCss = minifyCss(result.css);
fs.writeFileSync(path.join(assetsDir, 'app.css'), minifiedCss, 'utf8');

// Minify + hash erp-mobile.css so cPanel can serve it with 1-year immutable cache
const mobileCssPath = path.join(root, 'resources', 'css', 'erp-mobile.css');
const mobileCssRaw = fs.readFileSync(mobileCssPath, 'utf8');
const mobileCssMin = minifyCss(mobileCssRaw);
const mobileHash = crypto.createHash('sha256').update(mobileCssMin).digest('hex').slice(0, 8);
const mobileFileName = `erp-mobile-${mobileHash}.css`;
fs.writeFileSync(path.join(assetsDir, mobileFileName), mobileCssMin, 'utf8');

const jsInputPath = path.join(root, 'resources', 'js', 'app.js');
const jsContent = fs.existsSync(jsInputPath) ? fs.readFileSync(jsInputPath, 'utf8') : '';
fs.writeFileSync(path.join(assetsDir, 'app.js'), jsContent, 'utf8');

const manifest = {
    'resources/css/app.css': {
        file: 'assets/app.css',
        src: 'resources/css/app.css',
        isEntry: true,
    },
    'resources/css/erp-mobile.css': {
        file: `assets/${mobileFileName}`,
        src: 'resources/css/erp-mobile.css',
        isEntry: true,
    },
    'resources/js/app.js': {
        file: 'assets/app.js',
        src: 'resources/js/app.js',
        isEntry: true,
    },
};

fs.writeFileSync(
    path.join(buildDir, 'manifest.json'),
    JSON.stringify(manifest, null, 2),
    'utf8'
);

console.log(`Built static assets into public/build/ successfully (app.css: ${(minifiedCss.length / 1024).toFixed(1)} KB, ${mobileFileName}: ${(mobileCssMin.length / 1024).toFixed(1)} KB).`);
