import { defineConfig } from 'vite';

// The site review embed (resources/js/embed): one self-contained file,
// resources/embed-dist/review.js, that clients' dev sites load with a script
// tag as /embed/review.js. Served by the app (EmbedScriptController), not as
// a static file, so browsers are told to check for a newer one every time
// (the address never changes, so a cached copy would hang on for days).
// Built apart from the app (Preact, not React; no manifest, no hashing).
// `npm run build` builds it after the app; `npm run dev:embed` rebuilds it
// on save. It never touches public/build or public/hot.
export default defineConfig({
    publicDir: false,
    oxc: {
        jsx: { runtime: 'automatic', importSource: 'preact' },
    },
    build: {
        outDir: 'resources/embed-dist',
        emptyOutDir: true,
        target: 'es2019',
        minify: true,
        lib: {
            entry: 'resources/js/embed/review.jsx',
            formats: ['iife'],
            name: 'StudioReview',
            fileName: () => 'review.js',
        },
    },
});
