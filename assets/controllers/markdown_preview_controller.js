import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
export default class extends Controller {

    static targets = [ 'inputContainer', 'previewContainer' ];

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
    }

    async showPreview(event) {
        event?.stopImmediatePropagation();
        event?.preventDefault();

        this.inputContainerTarget.style.display = 'none';
        this.previewElement.innerHTML = 'loading...';
        this.previewContainerTarget.style.display = 'initial';

        try {
            const resp = await fetch('/ajax/preview_markdown', {
                body: JSON.stringify({ markdown: this.inputElement.value ?? '' }),
                headers: { 'Content-Type': 'application/json' },
                method: 'post',
            });
            const data = await resp.json();

            if(data.html != null) {
                this.previewElement.innerHTML = data.html;
                this.previewContainerTarget.style.display = 'initial';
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
