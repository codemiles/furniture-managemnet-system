/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './resources/views/welcome.blade.php',
        './resources/views/tracking/**/*.blade.php',
        './resources/views/errors/**/*.blade.php',
        './resources/js/app.js',
    ],
    theme: {
        extend: {},
    },
    plugins: [],
};
