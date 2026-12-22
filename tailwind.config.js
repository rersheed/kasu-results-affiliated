import defaultTheme from 'tailwindcss/defaultTheme';
import forms from '@tailwindcss/forms';

/** @type {import('tailwindcss').Config} */
export default {
    content: [
        './vendor/laravel/framework/src/Illuminate/Pagination/resources/views/*.blade.php',
        './storage/framework/views/*.php',
        './resources/views/**/*.blade.php',
        './resources/js/**/*.jsx',
    ],

    theme: {
        extend: {
            colors: {
                brand: { 50: '#f0f7f2', 100: '#dcebe0', 200: '#b9d7c2', 300: '#8bbd9a', 400: '#5a9c6e', 500: '#2f7a47', 600: '#1f6338', 700: '#185030', 800: '#143f27', 900: '#0f2f1d' },
                gold: { 400: '#e0b23a', 500: '#ca8a04', 600: '#a16207' },
            },
            fontFamily: {
                sans: ['Inter', 'Segoe UI', 'Roboto', ...defaultTheme.fontFamily.sans],
            },
        },
    },

    plugins: [forms],
};
