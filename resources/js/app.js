class AnalyticsChart extends HTMLElement {
    static observedAttributes = ['data-chart'];

    #chart;
    #renderVersion = 0;

    connectedCallback() {
        this.#draw();
    }

    disconnectedCallback() {
        this.#renderVersion++;
        this.#chart?.destroy();
        this.#chart = undefined;
    }

    attributeChangedCallback(name, previous, current) {
        if (previous !== current && this.isConnected) {
            this.#draw();
        }
    }

    async #draw() {
        const version = ++this.#renderVersion;
        const { default: Chart } = await import('chart.js/auto');
        if (version !== this.#renderVersion || !this.isConnected) {
            return;
        }

        const { type, label, values, ...style } = JSON.parse(this.dataset.chart);
        const canvas = this.querySelector('canvas');

        this.#chart?.destroy();
        this.#chart = new Chart(canvas, {
            type,
            data: {
                labels: Object.keys(values),
                datasets: [{ label, data: Object.values(values), ...style }],
            },
            options: {
                responsive: true,
                plugins: { legend: { display: false } },
                scales: { y: { beginAtZero: true } },
            },
        });
    }
}

customElements.define('analytics-chart', AnalyticsChart);

window.outreachEditor = (...args) => import('./outreach.js').then(module => module.mount(...args))
window.outreachPreview = (el, { text, entities }) => {
    el.replaceChildren()
    const stack = [{ el, end: text.length }]
    let cursor = 0
    const write = end => {
        stack.at(-1).el.append(text.slice(cursor, end))
        cursor = end
    }
    for (const entity of [...entities].sort((a, b) => a.offset - b.offset || b.length - a.length)) {
        while (stack.length > 1 && stack.at(-1).end <= entity.offset) {
            write(stack.at(-1).end)
            stack.pop()
        }
        write(entity.offset)
        const tag = document.createElement(({ bold: 'strong', italic: 'em', underline: 'u', strikethrough: 's', text_link: 'a' })[entity.type])
        if (entity.url) {
            tag.href = entity.url
            tag.title = entity.url
            tag.className = 'underline text-blue-700'
            tag.target = '_blank'
            tag.rel = 'noopener'
        }
        stack.at(-1).el.append(tag)
        stack.push({ el: tag, end: entity.offset + entity.length })
    }
    while (stack.length) {
        write(stack.at(-1).end)
        stack.pop()
    }
}
