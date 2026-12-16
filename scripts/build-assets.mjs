import fs from 'node:fs';
import path from 'node:path';
import postcss from 'postcss';
import tailwindcss from 'tailwindcss';
import autoprefixer from 'autoprefixer';

const root = process.cwd();
const buildDir = path.join(root, 'public', 'build');
const assetsDir = path.join(buildDir, 'assets');

fs.mkdirSync(assetsDir, { recursive: true });

const cssInputPath = path.join(root, 'resources', 'css', 'app.css');
const cssInput = fs.readFileSync(cssInputPath, 'utf8');

const result = await postcss([
    tailwindcss(path.join(root, 'tailwind.config.js')),
    autoprefixer(),
]).process(cssInput, { from: cssInputPath });

// Minify CSS for production bundle size
const minifiedCss = result.css
    .replace(/\/\*[\s\S]*?\*\//g, '')
    .replace(/\s*([{}:;,>~+])\s*/g, '$1')
    .replace(/;}/g, '}')
    .replace(/\s+/g, ' ')
    .trim();

fs.writeFileSync(path.join(assetsDir, 'app.css'), minifiedCss, 'utf8');

const jsInputPath = path.join(root, 'resources', 'js', 'app.js');
const jsContent = fs.existsSync(jsInputPath) ? fs.readFileSync(jsInputPath, 'utf8') : '';
fs.writeFileSync(path.join(assetsDir, 'app.js'), jsContent, 'utf8');

const manifest = {
    'resources/css/app.css': {
        file: 'assets/app.css',
        src: 'resources/css/app.css',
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

console.log('Built static assets into public/build/ successfully.');
