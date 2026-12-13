
app.component('v-dam-selection-link', {
    template: '#v-dam-selection-link-template',
    data() {
        return { t: JSON.parse('{\u0022open\u0022:\u0022Open\u0022,\u0022open-new-tab\u0022:\u0022Open in new tab\u0022,\u0022bookmark\u0022:\u0022Bookmark Directory\u0022,\u0022folder-upload\u0022:\u0022Upload Folder\u0022,\u0022copy\u0022:\u0022Copy\u0022,\u0022paste\u0022:\u0022Paste\u0022,\u0022copy-progress\u0022:\u0022Copy queued.\u0022,\u0022copy-done\u0022:\u0022Copied.\u0022,\u0022multi-note\u0022:\u0022:count selected. Choose a selection action to include them all.\u0022,\u0022approve-draft\u0022:\u0022Approve draft\u0022,\u0022approve-confirm\u0022:\u0022Make this draft available? Its dates stay the same. Existing links may show it once it is available.\u0022,\u0022draft-changed\u0022:\u0022This file is no longer a draft. Review its current availability.\u0022,\u0022share-selection\u0022:\u0022Share selected files\u0022,\u0022selection-name\u0022:\u0022Shared selection · :date\u0022,\u0022review-changed\u0022:\u0022This review was used, changed or expired. Check Shared links or review the selection again.\u0022,\u0022checking\u0022:\u0022Checking selected files…\u0022,\u0022link-count\u0022:\u0022:included of :total files can be shared.\u0022,\u0022excluded\u0022:\u0022Excluded from this link\u0022,\u0022excluded-note\u0022:\u0022Unavailable files and files you cannot share stay out, even if approved later.\u0022,\u0022skip-excluded\u0022:\u0022Continue without the excluded files\u0022,\u0022link-access\u0022:\u0022Anyone with the link can view these files for 30 days. Manage or revoke it in Shared links.\u0022,\u0022link-downloads\u0022:\u0022Allow downloads\u0022,\u0022create-link\u0022:\u0022Create public link\u0022,\u0022change-selection\u0022:\u0022Revise selection\u0022,\u0022copy-link\u0022:\u0022Copy link\u0022,\u0022close-link\u0022:\u0022Close\u0022,\u0022link-failed\u0022:\u0022Could not confirm the link. Check Shared links before trying again.\u0022,\u0022add-to-stack\u0022:\u0022Add selected files to this stack\u0022,\u0022add-to-stack-empty\u0022:\u0022Select the files to add first, then right-click the stack.\u0022,\u0022paste-file-started\u0022:\u0022Pasting file...\u0022,\u0022paste-folder-started\u0022:\u0022Pasting folder...\u0022,\u0022paste-done\u0022:\u0022Pasted successfully.\u0022,\u0022move-asset-started\u0022:\u0022Moving file...\u0022,\u0022move-folder-started\u0022:\u0022Moving folder...\u0022,\u0022move-done\u0022:\u0022Folder moved successfully.\u0022,\u0022move-asset-done\u0022:\u0022File moved successfully.\u0022,\u0022delete-done\u0022:\u0022Directory deleted successfully.\u0022}'), review: null, names: {}, opener: null,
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
                const { data } = await this.$axios.post("http://mothership.test/admin/dam/collections/selection/preview", { asset_ids: ids });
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
                const { data } = await this.$axios.post("http://mothership.test/admin/dam/collections/selection/link", {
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
