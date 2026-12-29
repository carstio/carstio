export function filterCarOptions(clientSelect, carSelect) {
    if (!carSelect) {
        return;
    }

    const clientId = clientSelect.value;
    let selectionVisible = false;
    for (const option of carSelect.options) {
        const visible = option.value === '' || option.dataset.clientId === clientId;
        option.hidden = !visible;
        option.disabled = !visible;
        if (option.selected && visible) {
            selectionVisible = true;
        }
    }

    if (!selectionVisible) {
        carSelect.value = '';
    }
}
