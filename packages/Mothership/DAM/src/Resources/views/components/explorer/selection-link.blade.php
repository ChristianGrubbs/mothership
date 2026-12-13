<v-dam-selection-link></v-dam-selection-link>
@pushOnce('scripts', 'dam-selection-link')
<script type="text/x-template" id="v-dam-selection-link-template">
    <dialog ref="dialog" data-dam-selection-link aria-labelledby="dam-selection-title"
        class="rounded-lg bg-white p-4 text-sm text-gray-800 shadow-lg dark:bg-cherry-900 dark:text-white"
        @cancel="saving && $event.preventDefault()" @close="closed">
        <h2 id="dam-selection-title" class="text-base font-semibold">@lang('dam::app.admin.explorer.context.share-selection')</h2>
        <p v-if="error" role="alert" class="my-3">@{{ error }}</p>
        <template v-else-if="url">
            <input ref="url" type="text" readonly :value="url" class="w-full my-3 px-2 rounded border dark:bg-cherry-800"
                aria-labelledby="dam-selection-title" @focus="$event.target.select()">
            <button type="button" class="primary-button" @click="copy">@{{ copied ? t['copy-done'] : t['copy-link'] }}</button>
        </template>
        <template v-else-if="review">
            <p class="mt-3 font-semibold" role="status">@{{ t['link-count'].replace(':included', review.included.length).replace(':total', review.included.length + review.excluded.length) }}</p>
            <ul class="my-2" v-if="review.included.length">
                <li v-for="id in review.included" :key="id">@{{ names[id] }} #@{{ id }}</li>
            </ul>
            <template v-if="review.excluded.length">
                <h3 class="mt-3 font-semibold">@{{ t.excluded }}</h3>
                <ul class="my-2">
                    <li v-for="id in review.excluded" :key="id">@{{ names[id] }} #@{{ id }}</li>
                </ul>
                <p>@{{ t['excluded-note'] }}</p>
                <label v-if="review.included.length" class="flex items-center gap-2">
                    <input type="checkbox" v-model="skip" :disabled="saving"> @{{ t['skip-excluded'] }}
                </label>
            </template>
            <template v-if="review.included.length">
                <p class="mt-3">@{{ t['link-access'] }}</p>
                <label class="flex items-center gap-2"><input type="checkbox" v-model="downloads" :disabled="saving"> @{{ t['link-downloads'] }}</label>
                <button type="button" class="primary-button" data-dam-publish-selection
                    :disabled="saving || (review.excluded.length > 0 && !skip)" @click="publish">@{{ t['create-link'] }}</button>
            </template>
        </template>
        <p v-else class="my-3" role="status">@{{ t.checking }}</p>
        <button type="button" class="secondary-button mt-2" :disabled="saving" @click="$refs.dialog.close()">
            @{{ url ? t['close-link'] : t['change-selection'] }}
        </button>
    </dialog>
</script>
<script type="module">
app.component('v-dam-selection-link', {
    template: '#v-dam-selection-link-template',
    data() {
        return { t: @js(trans('dam::app.admin.explorer.context')), review: null, names: {}, opener: null,
            attempt: 0, error: '', skip: false, downloads: true, saving: false, url: '', copied: false };
    },
    mounted() { this.$emitter.on('dam:share-selection', this.open); },
    beforeUnmount() { this.$emitter.off('dam:share-selection', this.open); },
    methods: {
        async open({ ids, names, opener }) {
            if (this.$refs.dialog.open) return;
            const attempt = ++this.attempt;
            Object.assign(this, { review: null, names, opener, skip: false, downloads: true, error: '', url: '', copied: false });
            this.$refs.dialog.showModal();
            try {
                const { data } = await this.$axios.post("{{ route('admin.dam.collections.selection.preview') }}", { asset_ids: ids });
                if (this.attempt === attempt) this.review = data;
            } catch (error) {
                if (this.attempt === attempt) this.error = error.response?.data?.message || this.t['link-failed'];
            }
        },
        closed() {
            this.attempt++;
            this.url = '';
            this.review = null;
            if (this.opener?.isConnected) this.opener.focus({ preventScroll: true });
        },
        async publish() {
            if (this.saving || !this.review?.review_id || (this.review.excluded.length && !this.skip)) return;
            this.saving = true;
            try {
                const { data } = await this.$axios.post("{{ route('admin.dam.collections.selection.link') }}", {
                    review_id: this.review.review_id, allow_download: this.downloads, skip_excluded: this.skip,
                });
                this.url = data.link.public_url;
                this.$nextTick(() => this.$refs.url?.focus());
            } catch (error) {
                this.error = error.response?.data?.message || this.t['link-failed'];
            } finally {
                this.saving = false;
            }
        },
        async copy() {
            try {
                await navigator.clipboard.writeText(this.url);
                this.copied = true;
            } catch {
                this.$refs.url?.select();
            }
        },
    },
});
</script>
@endPushOnce
