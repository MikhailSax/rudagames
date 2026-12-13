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
    const points = [...new Set([0, text.length, ...entities.flatMap(e => [e.offset, e.offset + e.length])])].sort((a,b) => a-b)
    for (let i=1; i<points.length; i++) {
        let node = document.createTextNode(text.slice(points[i-1], points[i]))
        for (const entity of entities.filter(e => e.offset <= points[i-1] && e.offset+e.length >= points[i])) {
            const tag = document.createElement(({bold:'strong',italic:'em',underline:'u',strikethrough:'s',text_link:'a'})[entity.type])
            if (entity.url) {
                tag.href = entity.url
                tag.className = 'underline text-blue-700'
                tag.target = '_blank'
                tag.rel = 'noopener'
            }
            tag.append(node)
            node = tag
        }
        el.append(node)
    }
}
