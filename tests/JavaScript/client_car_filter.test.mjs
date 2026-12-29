import test from 'node:test';
import assert from 'node:assert/strict';
import { filterCarOptions } from '../../assets/lib/client_car_filter.js';

function option(value, clientId, selected = false) {
    return {
        value,
        dataset: { clientId },
        selected,
        hidden: false,
        disabled: false,
    };
}

test('keeps only the selected client cars and preserves a valid selection', () => {
    const placeholder = option('', '');
    const johnCar = option('1', '10', true);
    const aliceCar = option('2', '20');
    const select = { options: [placeholder, johnCar, aliceCar], value: '1' };

    filterCarOptions({ value: '10' }, select);

    assert.equal(placeholder.hidden, false);
    assert.equal(placeholder.disabled, false);
    assert.equal(johnCar.hidden, false);
    assert.equal(johnCar.disabled, false);
    assert.equal(aliceCar.hidden, true);
    assert.equal(aliceCar.disabled, true);
    assert.equal(select.value, '1');
});

test('clears an incompatible selection and restores options when the client changes back', () => {
    const johnCar = option('1', '10');
    const aliceCar = option('2', '20', true);
    const select = { options: [option('', ''), johnCar, aliceCar], value: '2' };

    filterCarOptions({ value: '10' }, select);
    assert.equal(select.value, '');
    assert.equal(aliceCar.disabled, true);

    filterCarOptions({ value: '20' }, select);
    assert.equal(johnCar.hidden, true);
    assert.equal(aliceCar.hidden, false);
    assert.equal(aliceCar.disabled, false);
});

test('without a client only the placeholder remains available', () => {
    const placeholder = option('', '', true);
    const car = option('1', '10');
    const select = { options: [placeholder, car], value: '' };

    filterCarOptions({ value: '' }, select);

    assert.equal(placeholder.hidden, false);
    assert.equal(placeholder.disabled, false);
    assert.equal(car.hidden, true);
    assert.equal(car.disabled, true);
    assert.equal(select.value, '');
});

test('does nothing when the form has no car select', () => {
    assert.doesNotThrow(() => filterCarOptions({ value: '10' }, null));
});
