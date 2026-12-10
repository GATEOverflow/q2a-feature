(function () {
    'use strict';

    function initializeDropdown(root) {
        if (root.dataset.initialized === 'true') return;

        var selectId = root.getAttribute('data-select-id');
        var select = selectId ? document.getElementById(selectId) : null;
        var trigger = root.querySelector('.q2a-multiselect-trigger');
        var menu = root.querySelector('.q2a-multiselect-menu');
        var summary = root.querySelector('.q2a-multiselect-summary');

        if (!select || !trigger || !menu || !summary) return;
        root.dataset.initialized = 'true';

        var checkboxes = Array.prototype.slice.call(menu.querySelectorAll('input[type="checkbox"]'));
        var allValue = '__all__';

        function closeDropdown() {
            menu.hidden = true;
            trigger.setAttribute('aria-expanded', 'false');
            root.classList.remove('is-open');
        }

        function refreshFromSelect() {
            var selected = Array.prototype.filter.call(select.options, function (option) {
                return option.selected && option.value !== allValue;
            }).map(function (option) { return option.value; });
            var categoryOptions = Array.prototype.filter.call(select.options, function (option) {
                return option.value !== allValue;
            });
            var allSelected = selected.length === 0 || selected.length === categoryOptions.length;

            if (allSelected) {
                Array.prototype.forEach.call(select.options, function (option) {
                    option.selected = option.value === allValue;
                });
            }

            checkboxes.forEach(function (checkbox) {
                checkbox.checked = checkbox.value === allValue ? allSelected : selected.indexOf(checkbox.value) !== -1;
            });

            if (allSelected) {
                summary.textContent = checkboxes[0] ? checkboxes[0].nextElementSibling.textContent : 'All categories';
            } else if (selected.length === 1) {
                var selectedOption = Array.prototype.find.call(select.options, function (option) {
                    return option.value === selected[0];
                });
                summary.textContent = selectedOption ? selectedOption.textContent : '1 selected';
            } else {
                summary.textContent = selected.length + ' categories selected';
            }
        }

        function updateSelect(changedCheckbox) {
            var categoryChecks = checkboxes.filter(function (checkbox) { return checkbox.value !== allValue; });
            var allCheckbox = checkboxes.find(function (checkbox) { return checkbox.value === allValue; });

            if (changedCheckbox.value === allValue && changedCheckbox.checked) {
                categoryChecks.forEach(function (checkbox) { checkbox.checked = false; });
            } else if (changedCheckbox.value !== allValue) {
                if (allCheckbox) allCheckbox.checked = false;
                if (!categoryChecks.some(function (checkbox) { return checkbox.checked; }) && allCheckbox) {
                    allCheckbox.checked = true;
                }
            }

            var selectedValues = checkboxes.filter(function (checkbox) { return checkbox.checked; }).map(function (checkbox) {
                return checkbox.value;
            });
            Array.prototype.forEach.call(select.options, function (option) {
                option.selected = selectedValues.indexOf(option.value) !== -1;
            });

            refreshFromSelect();
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }

        trigger.addEventListener('click', function () {
            var willOpen = menu.hidden;
            document.querySelectorAll('.q2a-multiselect-menu').forEach(function (otherMenu) {
                otherMenu.hidden = true;
                var otherTrigger = otherMenu.parentElement.querySelector('.q2a-multiselect-trigger');
                if (otherTrigger) otherTrigger.setAttribute('aria-expanded', 'false');
                otherMenu.parentElement.classList.remove('is-open');
            });

            menu.hidden = !willOpen;
            trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
            root.classList.toggle('is-open', willOpen);
        });

        checkboxes.forEach(function (checkbox) {
            checkbox.addEventListener('change', function () { updateSelect(checkbox); });
        });

        select.addEventListener('change', refreshFromSelect);
        document.addEventListener('click', function (event) {
            if (!root.contains(event.target)) closeDropdown();
        });
        root.addEventListener('keydown', function (event) {
            if (event.key === 'Escape') {
                closeDropdown();
                trigger.focus();
            }
        });

        refreshFromSelect();
    }

    function initializeAll() {
        document.querySelectorAll('.q2a-multiselect').forEach(initializeDropdown);
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initializeAll);
    } else {
        initializeAll();
    }
})();
