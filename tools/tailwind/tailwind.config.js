/**
 * Build-time only. Generates public/assets/css/tailwind.min.css.
 *
 * Regenerate from project root:
 *   npx tailwindcss@3 -c tools/tailwind/tailwind.config.js \
 *       -i tools/tailwind/input.css \
 *       -o public/assets/css/tailwind.min.css --minify
 */
const brandScale = {
  50: 'rgb(var(--brand-50) / <alpha-value>)',
  100: 'rgb(var(--brand-100) / <alpha-value>)',
  200: 'rgb(var(--brand-200) / <alpha-value>)',
  300: 'rgb(var(--brand-300) / <alpha-value>)',
  400: 'rgb(var(--brand-400) / <alpha-value>)',
  500: 'rgb(var(--brand-500) / <alpha-value>)',
  600: 'rgb(var(--brand-600) / <alpha-value>)',
  700: 'rgb(var(--brand-700) / <alpha-value>)',
  800: 'rgb(var(--brand-800) / <alpha-value>)',
  900: 'rgb(var(--brand-900) / <alpha-value>)',
  950: 'rgb(var(--brand-950) / <alpha-value>)',
};

module.exports = {
  darkMode: 'class',
  content: [
    './public/**/*.php',
    './public/**/*.html',
    './public/**/*.js',
    './src/**/*.php',
  ],
  safelist: [
    {
      pattern: /(bg|text|border)-(slate|gray|zinc|blue|sky|indigo|violet|rose|amber|orange|emerald|pink|brand)-(50|100|200|300|400|500|600|700|800)/,
      variants: ['hover', 'focus'],
    },
  ],
  theme: {
    extend: {
      colors: {
        brand: brandScale,
        gold: {
          50: '#fbf7ec',
          100: '#f5ecd0',
          200: '#ecd189',
          300: '#e2c06a',
          400: '#d4b26c',
          500: '#c9a54a',
          600: '#b8892f',
          700: '#94691f',
          800: '#6e4f1a',
          900: '#4a3612',
        },
        page: 'var(--page)',
        surface: 'var(--surface)',
        sunken: 'var(--sunken)',
        ink: {
          strong: 'var(--ink-strong)',
          DEFAULT: 'var(--ink)',
          subtle: 'var(--ink-subtle)',
        },
      },
      fontFamily: {
        sans: ['"IBM Plex Sans Thai"', 'Inter', 'system-ui', 'sans-serif'],
      },
      boxShadow: {
        card: 'var(--shadow-card)',
        'card-hover': 'var(--shadow-hover)',
      },
    },
  },
};
