/**
 * Refresh the MES copy of SKFI's floor editor and 3D viewer from the compatible release.
 * In src after npm ci run
 *   node scripts/sync-skfi-floor.mjs C:\project\goland\new_aims_twin_compatible
 * Include public/skfi-floor in the same change. The deployed MES needs no SKFI source tree.
 */
import { mkdir, readFile, writeFile } from 'node:fs/promises'
import { basename, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { build, transform } from 'esbuild'
import postcss from 'postcss'

if (!process.argv[2]) throw new Error('Pass the compatible SKFI project directory.')
const web = resolve(process.argv[2], 'src/Scopia.WebAddon/wwwroot')
const outdir = fileURLToPath(new URL('../public/skfi-floor/', import.meta.url))
const header = '/* Generated from SKFI by scripts/sync-skfi-floor.mjs */'

// The standalone picker assumes a signed-in SKFI administrator. MES grants
// model upload and deletion separately, based on the library GET response.
// Fail on source drift so that a refresh cannot silently remove these checks.
async function modelPicker({ path }) {
    let contents = await readFile(path, 'utf8')
    function replace(from, to) {
        if (contents.split(from).length !== 2) throw new Error(`Review SKFI model picker hook ${from}`)
        contents = contents.replace(from, to)
    }
    replace('dialog.showModal()', `
        let canUpload = false, canDelete = false
        button('file').hidden = true
        dialog.showModal()`)
    replace('async function reload() {', `async function reload() {
        canUpload = canDelete = false`)
    replace('models = result.models.filter', `
        canUpload = result.can_upload === true
        canDelete = result.can_delete === true
        models = result.models.filter`)
    replace("button('delete').hidden = ", `
        button('file').hidden = !canUpload
        button('delete').hidden = !canDelete || `)
    replace('if (!input) return', 'if (!canUpload || !input) return')
    replace('const ready = local ||', 'const ready = local ? canUpload :')
    return { contents }
}

// Saved SKFI JSON files identify pins by machine_id. Resolve them before the
// editor compares the import to the MES IDs in its current equipment list.
async function floorEditor({ path }) {
    const contents = await readFile(path, 'utf8')
    const load = 'const result = json ? readFloorLayout(await file.text()) : await floorImage(file)'
    if (contents.split(load).length !== 2) throw new Error('Review SKFI floor import hook')
    // An empty named layout may import any eligible PLC, even before it has pins.
    const ids = 'const ids = new Set([...this.items.keys()].map(id => id.toUpperCase()))'
    const plan = 'freeFloorPlan(this.floorMachines(), result)'
    if ([ids, plan].some(key => contents.split(key).length !== 2)) throw new Error('Review SKFI floor membership hook')
    return { contents: contents
        .replace(load, load + '\n      if (json && result.pins.length && !signal.aborted) await this.importPins(result, signal)')
        .replace(ids, 'const ids = new Set(this.floorMachines(result).map(m => m.machine_id.toUpperCase()))')
        .replace(plan, 'freeFloorPlan(this.floorMachines(result), result)') }
}

// MES groups several SKFI states into one card. Filter the rendered pins, never the floor plan.
async function floorViewer({ path }) {
    const source = await readFile(path, 'utf8')
    const shown = "const shown = matches && (this.tone === 'all' || tone === this.tone)"
    if (source.split(shown).length !== 2) throw new Error('Review SKFI location filter hook')
    return { contents: source.replace(shown, shown + ' && (this.matchesLocation?.(machine) ?? true)') }
}

// SKFI's browser imports include independent cache keys for the same module.
// Keep a single copy and leave WebGL and polygon clipping as lazy imports.
const bundle = await build({
    absWorkingDir: web,
    stdin: {
        contents: `export { MobileFloorPage } from './ui-mobile-floor.js'
                   export { FactoryTwinPage } from './ui-factory-twin.js'
                   export { factoryTransition } from './ui-factory-events.js'
                   export { freeFloorPlan } from './ui-floor-layout.js'`,
        resolveDir: web,
    },
    plugins: [{
        name: 'skfi-versioned-imports',
        setup(builder) {
            builder.onLoad({ filter: /ui-factory-models\.js$/ }, modelPicker)
            builder.onLoad({ filter: /ui-mobile-floor\.js$/ }, floorEditor)
            builder.onLoad({ filter: /ui-factory-twin\.js$/ }, floorViewer)
            builder.onResolve({ filter: /^\.\/.*\.js\?v=/ }, ({ path, resolveDir }) => ({
                path: resolve(resolveDir, path.split('?')[0]),
            }))
        },
    }],
    outdir,
    entryNames: 'floor',
    chunkNames: '[name]',
    banner: { js: header },
    target: 'es2022',
    charset: 'utf8',
    format: 'esm',
    legalComments: 'inline',
    minify: true,
    bundle: true,
    splitting: true,
    write: false,
})

// Keep controls scoped to each SKFI root. The model picker is a native dialog on body.
const css = postcss.root()
for (const [file, root] of Object.entries({
    'mobile-floor.css': '.mobile-floor',
    'factory-models.css': '.factory-model-dialog',
    'floor-drawing.css': '.mobile-floor',
    'factory-twin.css': '.factory-ui',
})) {
    const sheet = postcss.parse(await readFile(join(web, file), 'utf8'))
    sheet.walkRules(rule => {
        if (/^\.(pane-visibility-controls|ms-extra)\b/.test(rule.selector)) return rule.remove()
        rule.selectors = rule.selectors.map(s => /^\.(mobile-floor|factory-model-dialog|factory-ui)\b/.test(s)
            ? s : `:where(${root}) ${s}`)
    })
    css.append(sheet)
}
// Standalone SKFI machine and NC history routes do not exist in MES.
css.append(`
    .mobile-floor .mf-links,
    .factory-ui .ft-actions a,
    .factory-ui .ft-actions [data-action="open-nc-history"],
    .factory-ui .ft-actions:not(:has([data-ft="models"])) { display:none }
`)
const { code } = await transform(css.toString(), { loader: 'css', minify: true, charset: 'utf8' })
await mkdir(outdir, { recursive: true })
await writeFile(join(outdir, 'floor.css'), header + '\n' + code)
for (const file of bundle.outputFiles) {
    // Normalize whitespace on generated Three.js shader lines.
    const output = basename(file.path) === 'factory-scene.js'
        ? file.text.replace(/[ \t]+$/gm, '').replace(/^ +(?=\t)/gm, '')
        : file.text
    await writeFile(file.path, output)
    console.log(basename(file.path), Buffer.byteLength(output))
}
