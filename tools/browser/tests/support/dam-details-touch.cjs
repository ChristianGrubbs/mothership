'use strict';

const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const root = path.resolve(__dirname, '../../../..');

// Keep the same mounted file selection across compact, split, flat and segmented viewports.
async function checkHeaderTouch({page}) {
    for (const theme of ['admin/default', 'dam']) {
        const build = path.join(root, 'public/themes', theme, 'build');
        const manifest = JSON.parse(fs.readFileSync(path.join(build, 'manifest.json')));
        const css = Object.values(manifest).find(entry => /^assets\/app-.*\.css$/.test(entry.file));
        await page.addStyleTag({path: path.join(build, css.file)});
    }
    await page.addStyleTag({path: path.join(root, 'public/pwa/device.css')});
    await page.addScriptTag({path: path.join(root, 'public/pwa/device.js')});
    // mountHeader supplies only the slots. Add the layout's title and action containers around them.
    await page.evaluate(() => {
        const actions = document.querySelector('#app > div');
        actions.className = 'flex flex-wrap gap-2 items-center';
        actions.dataset.damDetailActions = '';
        const header = document.createElement('div');
        header.setAttribute('data-dam-detail-header', '');
        header.setAttribute('data-fold-split', '');
        header.style.margin = '12px 16px';
        actions.before(header);
        const title = document.createElement('div');
        title.textContent = 'Selected file';
        header.append(title, actions);
    });
    for (const [width, height, split] of [
        [375, 812], [430, 932], [382, 580], [594, 368], [385, 571],
        [951, 585], [951, 585, 'columns'], [669, 867, 'rows'], [669, 867], [382, 618],
    ]) {
        await page.setViewportSize({width, height});
        const boxes = await page.evaluate(async ({width, height, split}) => {
            const segments = split === 'columns'
                ? [new DOMRect(0, 0, 455, height), new DOMRect(495, 0, width - 495, height)]
                : split === 'rows' ? [new DOMRect(0, 0, width, 414), new DOMRect(0, 454, width, height - 454)] : [];
            Object.defineProperty(window, 'viewport', {value: {segments}, configurable: true});
            window.dispatchEvent(new Event('resize'));
            await new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)));
            return ['[data-dam-member-download]', '[data-dam-back-to-cover]', '[data-dam-details-copy-asset-info]'].map(selector => {
                const el = document.querySelector(selector);
                const {x, y, width, height} = el.getBoundingClientRect();
                return {selector, x, y, width, height, hit: el.contains(document.elementFromPoint(x + width / 2, y + height / 2))};
            });
        }, {width, height, split});
        for (const box of boxes) {
            const label = JSON.stringify({width, height, split, box});
            assert.ok(box.width >= 44 && box.height >= 44 && box.hit, label);
            assert.ok(box.x >= 0 && box.x + box.width <= width && box.y >= 0 && box.y + box.height <= height, label);
            if (split === 'columns') assert.ok(box.x >= 495, label);
            if (split === 'rows') assert.ok(box.y >= 454, label);
        }
    }
    await page.locator('[data-dam-details-copy-asset-info]').tap();
    assert.match(await page.evaluate(() => window.copied), /file_id=2/);
}

module.exports = {checkHeaderTouch};
