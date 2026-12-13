
app.component('v-dam-explorer-ctx', {
    template: '#v-dam-explorer-ctx-template',
    emits: ['close','navigate','bookmark','refresh'],
    props: { x: Number, y: Number, item: Object, itemType: String, tabId: { type: String, required: true }, clipboard: { type: Object, default: null }, selection: { type: Object, default: null }, assets: { type: Array, default: () => [] } },

    data() {
        // The control that had focus when the menu opened (the card's ⋮ button): Escape and Tab hand focus back to it.
        return { offsetTop: 0, offsetLeft: 0, ready: false, opener: document.activeElement };
    },

    computed: {
        // Selection actions are offered only when the right-clicked file is part of that selection.
        selectedCount() { return (this.selection?.ids ?? []).length; },
        multiSelected() {
            return this.selectedCount > 1 && (this.selection.ids).some(i => i.type === 'asset' && Number(i.id) === Number(this.item?.id));
        },
        // Right-clicking outside the selection leaves it alone (as every item here does), so the stack is offered only from inside it.
        canCreateStack() {
            const files = (this.selection?.ids ?? []).filter(i => i.type === 'asset');
            return files.length > 1 && files.some(i => Number(i.id) === Number(this.item?.id)) && Number(this.item?.attachment_count || 0) <= 1;
        },
        finalTop()  { return this.y + this.offsetTop; },
        finalLeft() { return this.x + this.offsetLeft; },
    },

    mounted() {
        this.$nextTick(() => {
            const el = this.$el;
            if (! el) return;
            const r  = el.getBoundingClientRect();
            const vw = window.innerWidth;
            const vh = window.innerHeight;
            const pad = 8;
            let top, left;

            if (this.y + r.height + pad <= vh) {
                top = this.y;
            } else if (this.y - r.height - pad >= 0) {
                top = this.y - r.height;
            } else {
                top = Math.max(pad, vh - r.height - pad);
            }

            if (this.x + r.width + pad <= vw) {
                left = this.x;
            } else if (this.x - r.width - pad >= 0) {
                left = this.x - r.width;
            } else {
                left = Math.max(pad, vw - r.width - pad);
            }

            this.offsetTop  = top  - this.y;
            this.offsetLeft = left - this.x;
            this.ready = true;
            // Visible now, so focus can land: the first item takes it and the arrow keys walk the rest.
            this.$nextTick(() => this.focusItem(0));
        });
    },

    methods: {
        close()         { this.$emit('close'); },
        items()         { return Array.from(this.$el?.querySelectorAll('[role="menuitem"]:not([disabled])') ?? []); },
        focusItem(index) {
            const items = this.items();
            if (! items.length) return;
            const target = items[(index + items.length) % items.length];
            target.focus({ preventScroll: true });
            target.scrollIntoView({ block: 'nearest' });
        },
        // Menu keyboard pattern: arrows rove through the items, Home/End jump, Escape closes and returns focus to the trigger, Tab closes.
        onKeydown(event) {
            const items = this.items();
            const current = items.indexOf(document.activeElement);
            if (event.key === 'ArrowDown') { event.preventDefault(); this.focusItem(current + 1); }
            else if (event.key === 'ArrowUp') { event.preventDefault(); this.focusItem(current < 0 ? -1 : current - 1); }
            else if (event.key === 'Home') { event.preventDefault(); this.focusItem(0); }
            else if (event.key === 'End') { event.preventDefault(); this.focusItem(-1); }
            else if (event.key === 'Escape' || event.key === 'Tab') {
                event.stopPropagation();
                if (event.key === 'Escape') event.preventDefault();
                // Focus goes back before the menu unmounts, so Tab carries on from the trigger instead of from a removed item.
                if (this.opener?.isConnected) this.opener.focus({ preventScroll: true });
                this.close();
            }
        },
        doNavigate()    { this.$emit('navigate', this.item); this.close(); },
        doBookmark()    { this.$emit('bookmark', this.item); this.close(); },

        preview()     { this.$emitter.emit('dam-open-preview', this.item.id); this.close(); },
        // P4 organization: the picker acts on the selection when this file is part of it, else on this file.
        organize(focus) {
            const selected = (this.selection?.ids ?? []).filter((entry) => entry.type === 'asset').map((entry) => entry.id);
            const assetIds = selected.map(Number).includes(Number(this.item.id)) ? selected : [this.item.id];
            this.$emitter.emit('dam:organize-picker', { assetIds, focus });
            this.close();
        },
        organizeMember(action, delta = 0) { this.$emitter.emit(`dam:organize-member:${this.tabId}`, { asset: this.item, action, delta }); this.close(); },
        findSimilar() {
            this.$emitter.emit('dam:find-similar', { id: this.item.id, name: this.item.display_name || this.item.file_name, tabId: this.tabId });
            this.close();
        },
        edit()        { this.$navigate(`http://mothership.test/admin/dam/assets/edit/:id`.replace(':id', this.item.id)); },
        createStack() { this.$emitter.emit(`dam:explorer-create-stack:${this.tabId}`); this.close(); },
        addToStack()  { this.$emitter.emit(`dam:explorer-add-to-stack:${this.tabId}`, { asset: this.item }); this.close(); },
        renameAsset() { this.$emitter.emit(`dam:explorer-rename-asset:${this.tabId}`, { asset: this.item }); this.close(); },
        download()    {
            const url = `http://mothership.test/admin/dam/assets/download/:id`.replace(':id', this.item.id);
            // The Library's asset rows carry their thumbnail route as `path`; a stored path (no leading slash or scheme) is not a picture.
            const picture = String(this.item.thumbnail_url || this.item.path || '');
            const thumb = /^(https?:\/\/|\/)/.test(picture) ? picture : '';
            const name = this.item.file_name || this.item.display_name || '';
            this.close();
            // The preparing-download card (components/download/preparing.blade.php) when this page has it.
            if (window.damDownload) window.damDownload.start({ url, name, thumb }); else window.open(url, '_self');
        },
        ctxRefresh(delayed = false) {
            this.$emitter.emit(`dam:explorer-ctx-refresh:${this.tabId}`);
            if (delayed) setTimeout(() => this.$emitter.emit(`dam:explorer-ctx-refresh:${this.tabId}`), 800);
        },
        delAsset() {
            this.close();
            this.$emitter.emit('open-delete-modal', {
                message: window.MothershipStackDeleteMessage?.(this.item),
                agree: () => {
                    this.$axios.delete(`http://mothership.test/admin/dam/assets/destroy/:id`.replace(':id', this.item.id))
                        .then(({ data }) => { this.$emitter.emit('add-flash', { type: 'success', message: data.message ?? "Delete" }); this.ctxRefresh(); })
                        .catch(e => this.$emitter.emit('add-flash', { type: 'error', message: e?.response?.data?.message ?? "Something went wrong. Please try again." }));
                },
            });
        },
        renameDir()   { this.$emitter.emit('dam:open-rename-dir', { item: this.item }); this.close(); },
        copyStructure() {
            const tabId = this.tabId;
            this.close();
            this.$axios.post("http://mothership.test/admin/dam/directory/copy-structure", this.item)
                .then(({ data }) => {
                    this.$emitter.emit('add-flash', { type: 'success', message: data.message ?? "Copy queued." });
                    let attempts = 0;
                    const poll = () => {
                        if (++attempts > 15) return;
                        this.$axios.get(`http://mothership.test/admin/dam/action-request/status/:et`.replace(':et', 'copy_directory_structure'))
                            .then(({ data: d }) => {
                                if (d.status === 'completed') {
                                    this.$emitter.emit('add-flash', { type: 'success', message: "Action completed successfully." });
                                    this.$emitter.emit(`dam:explorer-ctx-refresh:${tabId}`);
                                } else if (d.status === 'failed') {
                                    this.$emitter.emit('add-flash', { type: 'error', message: d.message });
                                    this.$emitter.emit(`dam:explorer-ctx-refresh:${tabId}`);
                                } else { setTimeout(poll, 2000); }
                            }).catch(() => {});
                    };
                    setTimeout(poll, 1000);
                })
                .catch(e => this.$emitter.emit('add-flash', { type: 'error', message: e?.response?.data?.message ?? "Something went wrong. Please try again." }));
        },
        downloadZip() { const name = this.item.name; this.close(); this.downloadDirectoryZip(this.item.id, name); },
        async downloadDirectoryZip(id, name = '') {
            const url = `http://mothership.test/admin/dam/directory/zip-download/:id`.replace(':id', id);
            // The card shows from the moment the preflight starts and then carries the download itself.
            const card = window.damDownload?.start({ name, folder: true });
            try {
                const probe = await fetch(url, { headers: { Accept: 'application/json', 'X-Zip-Preflight': '1' }, credentials: 'same-origin' });
                if (probe.status !== 204 && probe.status !== 200) {
                    const body = await probe.json().catch(() => ({}));
                    const message = body.message || "Something went wrong. Please try again.";
                    // The card shows the failure itself; the flash is the fallback when the page has no card.
                    if (card) card.fail(message); else this.$emitter.emit('add-flash', { type: 'error', message });
                    return;
                }
            } catch (e) { /* network trouble on the probe: let the browser attempt the download itself */ }
            if (card) card.go(url); else window.open(url, '_self');
        },
        share()       { this.close(); this.$emitter.emit('open-share-modal', { targetType:'directory', targetId: this.item.id }); },
        requestUploads() { this.close(); this.$emitter.emit('open-upload-request-modal', { directoryId: this.item.id, directoryName: this.item.name }); },
        shareAsset()  { this.close(); this.$emitter.emit('open-share-modal', { targetType:'asset', targetId: this.item.id }); },
        shareSelection() {
            const ids = this.selection.ids.map(entry => Number(entry.id));
            this.close();
            const names = Object.fromEntries(this.assets.map(asset => [asset.id, asset.display_name || asset.file_name]));
            this.$emitter.emit('dam:share-selection', { ids, names, opener: this.opener });
        },
        approveDraft() {
            const url = `http://mothership.test/admin/dam/assets/:id/approve`.replace(':id', this.item.id);
            this.close();
            this.$emitter.emit('open-confirm-modal', {
                message: 'Make this draft available? Its dates stay the same. Existing links may show it once it is available.',
                agree: async () => {
                    try {
                        const { data } = await this.$axios.post(url);
                        this.$emitter.emit('add-flash', { type: 'success', message: data.message });
                    } catch (error) {
                        this.$emitter.emit('add-flash', { type: 'error', message: error.response?.data?.message || 'Something went wrong. Please try again.' });
                    } finally {
                        this.ctxRefresh();
                    }
                },
            });
        },
        /** Backfill 3D thumbnails for the folder this menu was opened on (ADR 0006). */
        generateModelThumbnails() {
            this.close();
            this.$emitter.emit(`dam:explorer-generate-model-thumbnails:${this.tabId}`, { directoryId: this.item.id, scope: 'directory' });
        },
        /** Same, for whatever the tab is currently showing. */
        generateModelThumbnailsHere() {
            this.close();
            this.$emitter.emit(`dam:explorer-generate-model-thumbnails:${this.tabId}`, { scope: 'current' });
        },
        uploadHere()       { this.close(); this.$emitter.emit(`dam:explorer-upload-here:${this.tabId}`, { directoryId: this.item.id }); },
        folderUploadHere() { this.close(); this.$emitter.emit(`dam:explorer-folder-upload-here:${this.tabId}`, { directoryId: this.item.id }); },
        createHere()       { this.close(); this.$emitter.emit('dam:open-create-dir', { item: this.item }); },
        // P8′: the templates list, with this folder as the destination for whatever is made.
        newFromTemplate()  { const id = this.item.id; this.close(); window.location.href = `http://mothership.test/admin/dam/templates?directory_id=${encodeURIComponent(id)}`; },
        doCopy() {
            this.$emitter.emit(`dam:explorer-copy:${this.tabId}`, { item: this.item, type: this.itemType });
            this.close();
        },
        doPaste() {
            this.$emitter.emit(`dam:explorer-paste:${this.tabId}`, { targetDirId: this.item.id });
            this.close();
        },
        delDir() {
            const tabId = this.tabId;
            const dirName = this.item?.name ?? '';
            this.close();
            this.$emitter.emit('open-delete-modal', {
                message: "Deleting this directory also deletes every subdirectory inside it, and that cannot be undone. Its files move to Trash, where they can be restored for 30 days.",
                agree: () => {
                    this.$emitter.emit(`dam:operation-overlay:show:${tabId}`, {
                        label: `Deleting directory ":name"…`.replace(':name', dirName),
                    });
                    this.$axios.delete(`http://mothership.test/admin/dam/directory/destroy/:id`.replace(':id', this.item.id))
                        .then(({ data }) => {
                            this.$emitter.emit('add-flash', { type: 'success', message: data.message ?? "Directory deleting in-progress" });
                            let attempts = 0;
                            const poll = () => {
                                if (++attempts > 15) {
                                    this.$emitter.emit(`dam:operation-overlay:hide:${tabId}`);
                                    return;
                                }
                                this.$axios.get(`http://mothership.test/admin/dam/action-request/status/:et`.replace(':et', 'delete_directory'))
                                    .then(({ data: d }) => {
                                        if (d.status === 'completed') {
                                            this.$emitter.emit(`dam:operation-overlay:hide:${tabId}`);
                                            this.$emitter.emit('add-flash', { type: 'success', message: "Directory deleted successfully." });
                                            this.$emitter.emit('dam:directory-deleted', { id: this.item.id });
                                            this.$emitter.emit(`dam:explorer-ctx-refresh:${tabId}`);
                                        } else if (d.status === 'failed') {
                                            this.$emitter.emit(`dam:operation-overlay:hide:${tabId}`);
                                            this.$emitter.emit('add-flash', { type: 'error', message: d.message });
                                            this.$emitter.emit(`dam:explorer-ctx-refresh:${tabId}`);
                                        } else { setTimeout(poll, 2000); }
                                    }).catch(() => { setTimeout(poll, 2000); });
                            };
                            setTimeout(poll, 1000);
                        })
                        .catch(e => {
                            this.$emitter.emit(`dam:operation-overlay:hide:${tabId}`);
                            this.$emitter.emit('add-flash', { type: 'error', message: e?.response?.data?.message ?? "Something went wrong. Please try again." });
                        });
                },
            });
        },
    },
});
