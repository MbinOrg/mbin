import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller {

    static targets = ['inputContainer', 'previewContainer'];

    inputElement;
    previewElement;

    connect() {
        super.connect();

        this.inputElement = this.inputContainerTarget.getElementsByTagName('textarea')[0];

        this.previewElement = this.previewContainerTarget.querySelector('.markdown-preview');
        if (!this.previewElement) {
            this.previewElement = document.createElement('div');
            this.previewElement.className = 'section markdown-preview';
            this.previewContainerTarget.appendChild(this.previewElement);
        }

        this.showInput();
    }

    showInput(event) {
        event?.stopImmediatePropagation();
        event?.preventDefault();

        this.previewContainerTarget.style.display = 'none';
        this.inputContainerTarget.style.display = 'initial';
        this.element.classList.add('input-active');
        this.element.classList.remove('preview-active');
    }

    async showPreview(event) {
        event?.stopImmediatePropagation();
        event?.preventDefault();

        this.inputContainerTarget.style.display = 'none';
        this.previewElement.innerHTML = 'loading...';
        this.previewContainerTarget.style.display = 'initial';
        this.element.classList.remove('input-active');
        this.element.classList.add('preview-active');

        try {
            const resp = await fetch('/ajax/preview_markdown', {
                body: JSON.stringify({ markdown: this.inputElement.value ?? '' }),
                headers: { 'Content-Type': 'application/json' },
                method: 'post',
            });
            const data = await resp.json();

            if (undefined !== data.html && null !== data.html) {
                this.previewElement.innerHTML = data.html;
            } else {
                console.error('got empty response for markdown preview');
                this.previewElement.innerHTML = '[error]';
            }
        } catch (err) {
            console.error('got error for markdown preview', err);
            this.previewElement.innerHTML = '[error]';
        }
    }
}
