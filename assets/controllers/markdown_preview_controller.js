import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    abortController;
    inputElement;
    previewElement;
    timerId;

    connect() {
        super.connect();

        this.inputElement = this.element.getElementsByClassName('form_body_input')[0];
        this.inputElement.addEventListener('keydown', this.handleInput.bind(this));

        const container = this.element.parentElement;
        this.previewElement = this.element.querySelector('.markdown-preview');
        if (!this.previewElement) {
            this.previewElement = document.createElement('div');
            this.previewElement.className = 'section markdown-preview';
            this.previewElement.style.display = 'none';
            container.insertAdjacentElement('afterend', this.previewElement);
        }
    }

    handleInput () {
        // fetch the preview if we got an input event and then the user stopped typing for at least a second
        if (this.timerId) {
            window.clearTimeout(this.timerId);
        }
        this.timerId = window.setTimeout(() => {
            this.abortController?.abort();
            this.abortController = new AbortController();
            fetch('/ajax/preview_markdown', {
                signal: this.abortController.signal,
                body: JSON.stringify({ markdown: this.inputElement.value }),
                headers: { 'Content-Type': 'application/json' },
                method: 'post',
            })
                .then((response) => response.json())
                .then((data) => {
                    if (data.html) {
                        this.previewElement.innerHTML = data.html;
                        this.previewElement.style.display = 'block';
                    } else {
                        console.error('got empty response for markdown preview');
                        this.previewElement.innerHTML = '[error]';
                        this.previewElement.style.display = 'none';
                    }
                })
                .catch((err) => {
                    console.error('got error for markdown preview', err);
                });
        }, 1000);
    }
}
