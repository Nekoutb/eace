// Alpine component for the « Dossier fournisseur » drop zone on the compliance
// page. A classic script (not a module) so it is defined before Alpine starts;
// the heavy PDF work lives in the Vite module resources/js/packet-reader.js,
// which it waits for lazily.
window.eacePacket = function (cfg) {
    // Raw file bytes stay outside Alpine's reactive proxies: pdf-lib needs real
    // typed arrays.
    let sources = [];

    const ready = () =>
        window.EacePacket
            ? Promise.resolve(window.EacePacket)
            : new Promise((resolve) => window.addEventListener('eace-packet-ready', () => resolve(window.EacePacket), { once: true }));

    const fill = (text, values) => Object.entries(values).reduce((s, [k, v]) => s.replaceAll(':' + k, v), text);

    return {
        t: cfg.t,
        state: 'drop', // drop | reading | review | sending | done
        over: false,
        progress: 0,
        pages: [],
        files: [],
        error: null,
        sent: { invoice: 0, acf: 0 },

        async load(fileList) {
            const files = [...(fileList || [])].filter((f) => /\.(pdf|jpe?g|png)$/i.test(f.name));
            if (!files.length) {
                this.error = this.t.bad_type;

                return;
            }

            this.error = null;
            this.state = 'reading';
            this.progress = 0;
            this.files = files;

            try {
                const reader = await ready();
                const result = await reader.readPacket(files, {
                    ownNiu: cfg.ownNiu,
                    classify: (dataUrl) => this.$wire.classifyPacketPage(dataUrl),
                    onProgress: (n) => (this.progress = n),
                });
                sources = result.sources;
                this.pages = result.pages;
                this.state = 'review';
            } catch (e) {
                console.error(e);
                this.error = this.t.read_failed;
                this.state = 'drop';
            }
        },

        of(type) {
            return this.pages.filter((p) => p.type === type);
        },

        setType(page, type) {
            page.type = type;
            page.sure = true;
        },

        get pending() {
            return this.pages.filter((p) => !p.type).length;
        },

        get acfNiu() {
            return this.of('acf').flatMap((p) => p.nius)[0] || null;
        },

        get invoiceNius() {
            return [...new Set(this.of('invoice').flatMap((p) => p.nius))];
        },

        get niuState() {
            if (!this.of('acf').length) return 'no_acf';
            if (!this.acfNiu || !this.invoiceNius.length) return 'unknown';

            return this.invoiceNius.includes(this.acfNiu) ? 'match' : 'mismatch';
        },

        get niuMessage() {
            return fill(this.t['niu_' + this.niuState], { acf: this.acfNiu || '', invoice: this.invoiceNius.join(', ') });
        },

        get summary() {
            return fill(this.t.summary, { invoice: this.of('invoice').length, acf: this.of('acf').length, other: this.of('other').length });
        },

        get canConfirm() {
            return this.state === 'review' && this.pending === 0 && (this.of('invoice').length > 0 || this.of('acf').length > 0);
        },

        get doneMessage() {
            return fill(this.t.done, { invoice: this.sent.invoice, acf: this.sent.acf });
        },

        upload(name, file) {
            return new Promise((resolve, reject) => this.$wire.upload(name, file, resolve, reject));
        },

        uploadMany(name, files) {
            return new Promise((resolve, reject) => this.$wire.uploadMultiple(name, files, resolve, reject));
        },

        async confirm() {
            if (!this.canConfirm) return;

            this.state = 'sending';
            this.error = null;
            const reader = await ready();
            const base = this.files[0].name.replace(/\.[^.]+$/, '');
            const invoice = this.of('invoice');
            const acf = this.of('acf');

            try {
                // The original packet, kept as evidence with its page map.
                if (this.files.length === 1 && this.files[0].size <= cfg.maxOriginal) {
                    await this.upload('packetUpload', this.files[0]);
                    await this.$wire.setPacketMap(this.pages.map((p) => ({ page: p.id, type: p.type })));
                }

                // ACF first: it fills the NIU and is checked on Harmony2.
                if (acf.length) {
                    await this.upload('acfUpload', await reader.buildPdf(sources, acf, base + ' - ACF.pdf'));
                }
                if (invoice.length) {
                    await this.uploadMany('invoiceUploads', [await reader.buildPdf(sources, invoice, base + ' - facture.pdf')]);
                }

                this.sent = { invoice: invoice.length, acf: acf.length };
                this.state = 'done';
            } catch (e) {
                console.error(e);
                this.error = this.t.send_failed;
                this.state = 'review';
            }
        },

        reset() {
            sources = [];
            this.pages = [];
            this.files = [];
            this.error = null;
            this.state = 'drop';
        },
    };
};
