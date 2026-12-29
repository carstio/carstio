import { Controller } from '@hotwired/stimulus';
import { filterCarOptions } from '../lib/client_car_filter.js';

export default class extends Controller {
    connect() {
        this.filter();
    }

    filter() {
        const form = this.element.form;
        if (!form) {
            return;
        }

        const carName = this.element.name.replace(/\[client\]$/, '[car]');
        filterCarOptions(this.element, form.elements.namedItem(carName));
    }
}
