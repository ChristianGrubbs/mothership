@pushOnce('scripts')
    <script type="text/x-template" id="v-dam-watermark-template">
        <x-admin::modal ref="dialog" type="large" :viewport-fit="true" v-on:toggle="onToggle" v-on:close="reset">
            <x-slot:header>
                <h2 class="text-lg font-bold text-gray-800 dark:text-white">@{{ t.watermark.title }}</h2>
            </x-slot>
            <x-slot:content>
                <div v-if="source" data-dam-watermark-dialog class="flex flex-col gap-3 py-2">
                    <p class="truncate text-sm font-medium">@{{ source.file_name }}</p>
                    <div ref="stage" class="relative mx-auto overflow-hidden rounded-lg bg-black"
                        :style="{ aspectRatio: aspect, width: 'min(100%, calc(36vh * ' + aspect + '))' }"
                        data-dam-watermark-stage>
                        <video v-if="video" :src="video" class="absolute inset-0 h-full w-full" controls muted playsinline
                            preload="metadata" v-on:loadedmetadata="measure" v-on:error="video = null"></video>
                        <img v-if="overlay" :key="overlay.file_id" :src="overlay.url" :alt="overlay.name"
                            class="absolute select-none touch-none cursor-move" draggable="false" tabindex="0"
                            data-dam-watermark-image :style="placement"
                            v-on:pointerdown.prevent="begin" v-on:pointermove="move" v-on:lostpointercapture="drag = null"
                            v-on:keydown="nudge" v-on:load="measureImage" v-on:error="imageFailed">
                    </div>
                    <p v-if="! video && ! busy" class="text-sm">@{{ t.watermark.unavailable }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" class="secondary-button" data-dam-watermark-pick :disabled="busy" v-on:click="pick">
                            @{{ t.viewer['choose-watermark'] }}
                        </button>
                        <select v-if="images.length" class="min-w-0 max-w-full flex-1 rounded-md border p-2 text-sm dark:bg-cherry-900"
                            :aria-label="t.params.overlay_asset_id" :disabled="busy" v-model="chosen">
                            <option v-for="image in images" :key="image.file_id" :value="image.file_id">@{{ image.name }}</option>
                        </select>
                        <button v-if="overlay" type="button" class="secondary-button" :disabled="busy" v-on:click="submit('remove-image')">
                            @{{ t.watermark.forget }}
                        </button>
                    </div>
                    <template v-if="overlay">
                        <p class="text-xs text-gray-600 dark:text-gray-300">@{{ t.watermark.hint }}</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <label v-for="key in ['scale', 'opacity']" :key="key" class="text-sm">
                                @{{ t.params[key] }} · @{{ Math.round(settings[key] * 100) }}%
                                <input type="range" class="block w-full h-8" min="0.05" max="1" step="0.01"
                                    :disabled="busy" v-model.number="settings[key]">
                            </label>
                        </div>
                        <div v-if="ratio" class="flex flex-wrap items-center gap-2">
                            <select v-if="available.length" v-model.number="layoutIndex" :disabled="busy"
                                :aria-label="t.watermark.restore" v-on:change="restore"
                                class="min-w-0 max-w-full rounded-md border p-2 text-sm dark:bg-cherry-900" data-dam-watermark-layout>
                                <option v-for="(item, index) in available" :key="index" :value="index">
                                    @{{ index + 1 }} · @{{ Math.round(item.scale * 100) }}% · X @{{ Math.round(item.x * 100) }}% · Y @{{ Math.round(item.y * 100) }}% · @{{ t.params.opacity }} @{{ Math.round(item.opacity * 100) }}%
                                </option>
                            </select>
                            <button v-if="saved" type="button" class="secondary-button" :disabled="busy" v-on:click="restore">
                                @{{ t.watermark.restore }}
                            </button>
                            <button v-if="saved" type="button" class="secondary-button" :disabled="busy" v-on:click="submit('remove-layout')">
                                @{{ t.watermark.remove }}
                            </button>
                            <button type="button" class="secondary-button" :disabled="busy || ! imageReady" v-on:click="submit('layout')" data-dam-watermark-save>
                                @{{ t.watermark.save }} · @{{ ratio }}
                            </button>
                        </div>
                    </template>
                    <p v-if="message" role="status" class="text-sm">@{{ message }}</p>
                    <button type="button" class="primary-button self-end" :disabled="busy || ! imageReady" v-on:click="submit('download')" data-dam-watermark-render>
                        @{{ t.watermark.title }}
                    </button>
                    <a v-if="ready" class="self-end text-sm underline" :href="ready" data-dam-download>@{{ t.watermark.again }}</a>
                </div>
            </x-slot>
        </x-admin::modal>
    </script>
    <script type="module">
        app.component('v-dam-watermark', {
            template: '#v-dam-watermark-template',
            data() {
                return {
                    t: @js(trans('dam::app.admin.batch')),
                    url: @js(route('admin.dam.watermarks.options')),
                    source: null, video: null, aspect: 16/9, ratio: null,
                    images: [], layouts: [], layoutIndex: 0, chosen: null, imageReady: false, imageAspect: 1, drag: null,
                    settings: {}, busy: false, message: '', ready: '',
                };
            },
            computed: {
                overlay() { return this.images.find(image => image.file_id === this.chosen); },
                available() { return this.layouts.filter(layout => layout.overlay_file_id === this.chosen && layout.ratio === this.ratio); },
                saved() { return this.available[this.layoutIndex]; },
                placement() {
                    const {x, y, scale, opacity} = this.settings;
                    return {
                        width: Math.min(scale, this.imageAspect / this.aspect) * 100 + '%', height: 'auto',
                        left: x * 100 + '%', top: y * 100 + '%',
                        transform: 'translate(' + (-100 * x) + '%, ' + (-100 * y) + '%)', opacity,
                    };
                },
            },
            watch: {
                chosen() { this.imageReady = false; this.layoutIndex = 0; this.restore(); },
            },
            mounted() {
                this.$emitter.on('dam:watermark-open', this.open);
                this.$emitter.on('dam:stack-file-shown', this.close);
                this.$emitter.on('dam-asset-changed', this.close);
            },
            beforeUnmount() {
                this.$emitter.off('dam:watermark-open', this.open);
                this.$emitter.off('dam:stack-file-shown', this.close);
                this.$emitter.off('dam-asset-changed', this.close);
                this.reset();
            },
            methods: {
                open(source) {
                    this.reset();
                    this.source = {...source};
                    this.$refs.dialog.open();
                    this.load();
                },
                close() { if (this.source) this.$refs.dialog.close(); },
                onToggle(event) { if (! event.isActive) this.reset(); },
                reset() {
                    clearTimeout(this._poll);
                    this.source = null;
                    this.chosen = this.video = this.ratio = null;
                    this.images = []; this.layouts = [];
                    this.message = this.ready = '';
                    this.busy = this.imageReady = false;
                    this.aspect = 16/9;
                },
                ids() { return {asset_id: this.source.asset_id, file_id: this.source.file_id}; },
                async load(picked) {
                    const source = this.source;
                    this.busy = true;
                    this.message = '';
                    try {
                        const {data} = await this.$axios.get(this.url, {params: {...this.ids(), picked}});
                        if (source !== this.source) return;
                        this.images = data.images;
                        this.layouts = data.layouts;
                        this.chosen = data.images[0]?.file_id ?? null;
                        this.video = data.video;
                        this.ratio = data.ratio;
                        if (this.ratio) {
                            const [w, h] = this.ratio.split(':').map(Number);
                            this.aspect = w / h;
                        }
                    } catch (_) {
                        if (source === this.source) this.message = this.t.watermark.failed;
                    } finally {
                        if (source === this.source) this.busy = false;
                    }
                },
                pick() {
                    const source = this.source;
                    this.$emitter.emit('dam-asset-picker:open', {
                        choose: true, max: 1, onlyExtensions: ['png', 'jpg', 'jpeg', 'webp', 'gif', 'bmp'],
                        onAssign: ids => { if (source === this.source && ids[0]) this.load(Number(ids[0])); },
                    });
                },
                restore() {
                    const {x, y, scale, opacity} = this.saved || {x: 0.96, y: 0.96, scale: 0.2, opacity: 0.8};
                    this.settings = {x, y, scale, opacity};
                },
                measure({target}) {
                    if (! this.ratio && target.videoHeight) this.aspect = target.videoWidth / target.videoHeight;
                },
                measureImage({target}) {
                    this.imageAspect = target.naturalWidth / target.naturalHeight;
                    this.imageReady = true;
                },
                imageFailed() {
                    this.imageReady = false;
                    this.message = this.t.validation['overlay-unavailable'];
                },
                begin(event) {
                    if (this.busy) return;
                    const image = event.currentTarget;
                    image.setPointerCapture(event.pointerId);
                    this.drag = {x: event.clientX, y: event.clientY, start: {...this.settings},
                        width: this.$refs.stage.clientWidth - image.clientWidth, height: this.$refs.stage.clientHeight - image.clientHeight};
                },
                move(event) {
                    const drag = this.drag;
                    if (! drag || this.busy || ! event.currentTarget.hasPointerCapture(event.pointerId)) return;
                    this.position(drag.start.x + (event.clientX - drag.x) / (drag.width || 1),
                        drag.start.y + (event.clientY - drag.y) / (drag.height || 1));
                },
                nudge(event) {
                    const delta = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]}[event.key];
                    if (! delta || this.busy) return;
                    event.preventDefault();
                    this.position(this.settings.x + delta[0] / 100, this.settings.y + delta[1] / 100);
                },
                position(x, y) {
                    this.settings.x = Math.max(0, Math.min(1, x));
                    this.settings.y = Math.max(0, Math.min(1, y));
                },
                async submit(action) {
                    if (! this.overlay || this.busy || (! this.imageReady && ! action.startsWith('remove'))) return;
                    const source = this.source;
                    this.busy = true;
                    this.message = action === 'download' ? this.t.watermark.rendering : '';
                    this.ready = '';
                    try {
                        const {data} = await this.$axios.post(this.url, {
                            ...this.ids(), action, ratio: this.ratio, ...(action === 'remove-layout' ? this.saved : this.settings),
                            overlay_asset_id: this.overlay.asset_id, overlay_file_id: this.overlay.file_id,
                        });
                        if (source !== this.source) return;
                        if (action !== 'download') {
                            this.images = data.images;
                            this.layouts = data.layouts;
                            this.layoutIndex = 0;
                            if (action === 'remove-image') this.chosen = this.images[0]?.file_id ?? null;
                            this.restore();
                            this.busy = false;
                            this.message = action === 'layout' ? this.t.watermark.saved : '';
                        } else {
                            this.poll(data.url, source);
                        }
                    } catch (error) { this.fail(source, error.response?.data?.errors?.layout?.[0]); }
                },
                async poll(url, source) {
                    try {
                        const {data} = await this.$axios.get(url);
                        if (source !== this.source) return;
                        if (data.state === 'queued' || data.state === 'running') {
                            this._poll = setTimeout(() => this.poll(url, source), 2000);
                            return;
                        }
                        if (data.state !== 'ready') return this.fail(source);
                        this.ready = url + '?download=1';
                        this.busy = false;
                        this.message = this.t.watermark.ready;
                        if (window.damDownload) window.damDownload.start({url: this.ready, name: source.file_name});
                        else window.location.assign(this.ready);
                    } catch (_) { this.fail(source); }
                },
                fail(source, message) {
                    if (source !== this.source) return;
                    this.busy = false;
                    this.message = message || this.t.watermark.failed;
                },
            },
        });
    </script>
@endPushOnce

<v-dam-watermark></v-dam-watermark>
