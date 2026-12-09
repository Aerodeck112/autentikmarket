// Editor vizual pentru articolele de blog (Tiptap). Se încarcă doar pe paginile care îl folosesc
// (import dinamic → fișier separat), iar HTML-ul rezultat e curățat din nou pe server la salvare.
export function richEditor(uploadUrl, labels = {}) {
    let editor = null; // în afara obiectului reactiv Alpine (Tiptap nu suportă proxy-uri)

    return {
        tick: 0,
        ready: false,
        uploading: false,

        async init() {
            const [{ Editor }, { default: StarterKit }, { default: Link }, { default: Image }, { default: Youtube }, { default: Placeholder }, { default: TextAlign }] = await Promise.all([
                import('@tiptap/core'),
                import('@tiptap/starter-kit'),
                import('@tiptap/extension-link'),
                import('@tiptap/extension-image'),
                import('@tiptap/extension-youtube'),
                import('@tiptap/extension-placeholder'),
                import('@tiptap/extension-text-align'),
            ]);
            const input = this.$refs.input;
            editor = new Editor({
                element: this.$refs.editor,
                extensions: [
                    StarterKit.configure({ heading: { levels: [2, 3] } }),
                    Link.configure({ openOnClick: false, autolink: true, HTMLAttributes: { rel: 'noopener nofollow' } }),
                    Image.configure({ inline: false }),
                    Youtube.configure({ nocookie: true, width: 640, height: 360 }),
                    Placeholder.configure({ placeholder: labels.placeholder || '' }),
                    TextAlign.configure({ types: ['heading', 'paragraph'] }),
                ],
                content: input.value,
                editorProps: { attributes: { class: 'prose-am rich-editor-area' } },
                onUpdate: ({ editor: e }) => { input.value = e.isEmpty ? '' : e.getHTML(); this.tick++; },
                onSelectionUpdate: () => { this.tick++; },
            });
            this.ready = true;
        },

        destroy() { editor?.destroy(); },

        is(name, attrs = {}) { this.tick; return editor ? editor.isActive(name, attrs) : false; },

        cmd(name, ...args) { editor?.chain().focus()[name](...args).run(); this.tick++; },

        link() {
            const previous = editor.getAttributes('link').href || 'https://';
            const url = window.prompt(labels.linkPrompt || 'URL', previous);
            if (url === null) return;
            if (url === '' || url === 'https://') { editor.chain().focus().extendMarkRange('link').unsetLink().run(); return; }
            editor.chain().focus().extendMarkRange('link').setLink({ href: url }).run();
        },

        video() {
            const url = window.prompt(labels.videoPrompt || 'YouTube URL');
            if (url) editor.chain().focus().setYoutubeVideo({ src: url }).run();
        },

        async image(event) {
            const file = event.target.files?.[0];
            event.target.value = '';
            if (!file) return;
            this.uploading = true;
            const body = new FormData();
            body.append('image', file);
            const res = await window.amFetch(uploadUrl, { method: 'POST', body });
            this.uploading = false;
            if (!res.ok || !res.data?.url) {
                window.alert(res.data?.message || labels.uploadError || 'Upload error');
                return;
            }
            const alt = window.prompt(labels.altPrompt || '', '') || '';
            editor.chain().focus().setImage({ src: res.data.url, alt }).run();
        },

        /** „Copiază din RO” în varianta HU (ca punct de plecare pentru traducere). */
        setHtml(html) { editor?.commands.setContent(html || ''); this.$refs.input.value = html || ''; this.tick++; },
        html() { return editor ? (editor.isEmpty ? '' : editor.getHTML()) : this.$refs.input.value; },
    };
}
