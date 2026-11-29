import {defineConfig} from 'vite';
import tailwindcss from 'tailwindcss';
export default defineConfig({
  define:{'process.env.NODE_ENV':JSON.stringify('production')},
  css:{postcss:{plugins:[tailwindcss({content:['./src/stack.jsx'],corePlugins:{preflight:false}})]}},
  build:{outDir:'assets',emptyOutDir:false,lib:{entry:'src/stack.jsx',formats:['es'],fileName:()=> 'stack.js'}}
});
