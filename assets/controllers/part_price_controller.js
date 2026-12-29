import { Controller } from '@hotwired/stimulus';

/**
 * Suggest a part's sell price from its cost and the configured markup, and
 * fill a line when a catalog part is selected. The suggested price remains
 * editable.
 */
export default class extends Controller {
    static values = { markup: Number };

    connect() {
        this.onChange = (event) => this.pick(event);
        this.onInput = (event) => this.price(event);
        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('input', this.onInput);
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('input', this.onInput);
    }

    pick(event) {
        const select = event.target;
        if (!select.matches('select[id$="_part"]') || !select.value) {
            return;
        }
        const row = select.closest('.collection-item');
        const catalog = JSON.parse(this.element.dataset.partPriceCatalog || '{}');
        const part = catalog[select.value];
        if (!row || !part) {
            return;
        }

        const set = (suffix, value) => {
            const field = row.querySelector(`[id$="_${suffix}"]`);
            if (field && value !== null && value !== '') {
                field.value = value;
            }
        };

        set('name', part.name);
        set('costPrice', part.cost);
        set('unitPrice', part.sell ?? this.sellFrom(part.cost));

        const quantity = row.querySelector('[id$="_quantity"]');
        if (quantity && !(Number(quantity.value) > 0)) {
            quantity.value = '1';
        }
    }

    price(event) {
        const cost = event.target;
        if (!cost.matches('input[id$="_costPrice"]')) {
            return;
        }
        const scope = cost.closest('.collection-item') || this.element;
        const sell = scope.querySelector('[id$="_unitPrice"], [id$="_sellPrice"]');
        const value = this.sellFrom(cost.value);
        if (sell && value !== null) {
            sell.value = value;
        }
    }

    sellFrom(cost) {
        const amount = Number(cost);
        if (cost === null || cost === '' || !Number.isFinite(amount) || amount < 0) {
            return null;
        }

        return (Math.round(amount * (100 + this.markupValue) + 1e-6) / 100).toFixed(2);
    }
}
