const {test} = require('node:test');
const assert = require('node:assert/strict');
const path = require('node:path');
const {launchBrowser} = require('../launch-browser.cjs');
const {bladeComponent} = require('../fixtures/blade.cjs');
const root = path.resolve(__dirname, '../../..');
const playwrightPath = process.env.MOTHERSHIP_PLAYWRIGHT_MODULE_PATH;
const browserTest = playwrightPath ? test : test.skip;

browserTest('approval refreshes the tab, sharing requires a reviewed selection across touch layouts', async () => {
    const browser = await launchBrowser({playwrightPath});
    try {
        const page = await browser.newPage({viewport: {width: 382, height: 580}, hasTouch: true});
        page.setDefaultTimeout(4500);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setContent('<!doctype html><div id="app"></div>');
        for (const theme of ['admin/default', 'dam']) {
            const build = path.join(root, 'public/themes', theme, 'build');
            const app = Object.values(require(path.join(build, 'manifest.json'))).find(entry => /^assets\/app-.*\.css$/.test(entry.file));
            await page.addStyleTag({path: path.join(build, app.file)});
        }
        await page.addStyleTag({path: path.join(root, 'public/pwa/device.css')});
        await page.addScriptTag({path: path.join(root, 'public/pwa/device.js')});
        await page.addScriptTag({path: process.env.MOTHERSHIP_VUE_RUNTIME_PATH || path.join(root, 'packages/Mothership/DAM/node_modules/vue/dist/vue.global.js')});
        await page.evaluate(({menu, dialog}) => {
            const listeners = {};
            window.calls = [];
            const app = Vue.createApp({
                template: `<v-dam-explorer-ctx v-if="show" :x="50" :y="60" :item="files[0]" :selection="{ids}" :assets="files"
                    item-type="asset" tab-id="test" @close="show=false"></v-dam-explorer-ctx><v-dam-selection-link></v-dam-selection-link>`,
                data: () => ({show: true, ids: [], files: [{id: 9, availability: 'draft', can_approve: true, file_name: 'Draft.pdf'}, {id: 11, file_name: 'Photo.png'}]}),
            });
            app.config.globalProperties.$emitter = {
                on(name, fn) { listeners[name] = fn; }, off() {},
                emit(name, payload) {
                    if (name === 'open-confirm-modal') window.confirmDraft = payload.agree;
                    if (name.startsWith('dam:explorer-ctx-refresh:')) window.refreshed = name;
                    listeners[name]?.(payload);
                },
            };
            app.config.globalProperties.$axios = {async post(url, body) {
                calls.push([new URL(url).pathname, body]);
                if (url.endsWith('/approve')) return {data: {message: 'Saved'}};
                if (url.endsWith('/preview')) return {data: {review_id: 'review', included: [11], excluded: [9]}};
                return {data: {link: {public_url: 'https://example.test/share/sample'}}};
            }};
            for (const [id, component] of [['v-dam-explorer-ctx', menu], ['v-dam-selection-link', dialog]]) {
                const template = document.createElement('script');
                template.id = id + '-template';
                template.type = 'text/x-template';
                template.textContent = component.template;
                document.body.append(template);
                new Function('app', component.script)(app);
            }
            window.vm = app.mount('#app');
        }, {menu: bladeComponent('explorer-ctx'), dialog: bladeComponent('selection-link')});
        await page.locator('[data-dam-approve-draft]').tap();
        assert.equal(await page.evaluate(() => calls.length), 0);
        await page.evaluate(() => window.confirmDraft());
        assert.equal(await page.evaluate(() => window.refreshed), 'dam:explorer-ctx-refresh:test');
        await page.evaluate(() => {
            vm.ids = vm.files.map(({id}) => ({id, type: 'asset'}));
            vm.show = true;
        });
        assert.equal(await page.locator('[data-dam-approve-draft]').count(), 0);
        await page.locator('[data-dam-share-selection]').tap();
        const dialog = page.locator('[data-dam-selection-link]');
        const publish = dialog.locator('[data-dam-publish-selection]');
        assert.equal(await publish.isDisabled(), true);
        assert.match(await dialog.innerText(), /1 of 2/);
        assert.match(await dialog.innerText(), /Draft.pdf/);
        await dialog.getByLabel('Continue without the excluded files').check();
        await dialog.getByLabel('Allow downloads').uncheck();
        for (const [width, height, split] of [[594, 368], [951, 585, 'columns'], [669, 867, 'rows'], [385, 571]]) {
            await page.setViewportSize({width, height});
            await page.evaluate(async split => {
                const segments = split === 'columns'
                    ? [new DOMRect(0, 0, 455, innerHeight), new DOMRect(495, 0, 456, innerHeight)]
                    : split === 'rows' ? [new DOMRect(0, 0, innerWidth, 410), new DOMRect(0, 450, innerWidth, 417)] : [];
                Object.defineProperty(window, 'viewport', {value: {segments}, configurable: true});
                dispatchEvent(new Event('resize'));
                await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            }, split);
            const box = await dialog.boundingBox();
            assert.ok(box.x >= 0 && box.y >= 0 && box.x + box.width <= width && box.y + box.height <= height, JSON.stringify(box));
            if (split === 'columns') assert.ok(box.x >= 495);
            if (split === 'rows') assert.ok(box.y >= 450);
            assert.ok(await publish.isEnabled());
        }
        await publish.tap();
        assert.equal(await dialog.locator('input[readonly]').inputValue(), 'https://example.test/share/sample');
        assert.deepEqual(await page.evaluate(() => calls), [
            ['/admin/dam/assets/9/approve', undefined],
            ['/admin/dam/collections/selection/preview', {asset_ids: [9, 11]}],
            ['/admin/dam/collections/selection/link', {review_id: 'review', allow_download: false, skip_excluded: true}],
        ]);
        assert.deepEqual(errors, []);
    } finally {
        await browser.close();
    }
});
