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
