(function () {
    'use strict';

    var sidebar = document.querySelector('.sidebar');
    var menuButton = document.querySelector('.menu-button');
    var overlay = document.querySelector('.sidebar-overlay');

    function closeMenu() {
        if (!sidebar) return;
        sidebar.classList.remove('is-open');
        if (overlay) {
            overlay.classList.remove('is-visible');
            overlay.hidden = true;
        }
        if (menuButton) menuButton.setAttribute('aria-expanded', 'false');
    }

    if (menuButton && sidebar) {
        menuButton.addEventListener('click', function () {
            var open = sidebar.classList.toggle('is-open');
            menuButton.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (overlay) {
                overlay.hidden = !open;
                overlay.classList.toggle('is-visible', open);
            }
        });
    }
    if (overlay) overlay.addEventListener('click', closeMenu);

      document.querySelectorAll('.password-toggle').forEach(function (button) {
        button.addEventListener('click', function () {
            var input = document.getElementById(button.getAttribute('aria-controls'));
            if (!input) return;
            var visible = input.type === 'text';
            input.type = visible ? 'password' : 'text';
            button.textContent = visible ? 'Afficher' : 'Masquer';
            button.setAttribute('aria-pressed', visible ? 'false' : 'true');
        });
    });

    document.querySelectorAll('[data-close-dialog]').forEach(function (button) {
        button.addEventListener('click', function () {
            var dialog = button.closest('dialog');
            if (dialog) dialog.close();
        });
    });


    function formatAriary(value) {
        return new Intl.NumberFormat('fr-MG', { maximumFractionDigits: 0 }).format(value) + ' Ar';
    }

    var orderLines = document.getElementById('order-lines');
    var totalElement = document.querySelector('[data-order-total]');
    function recalculateOrder() {
        if (!orderLines) return;
        var total = 0;
        orderLines.querySelectorAll('.order-line').forEach(function (line) {
            var quantity = parseInt(line.querySelector('[data-quantity]').value, 10) || 0;
            var price = parseInt(line.dataset.price, 10) || 0;
            var subtotal = quantity * price;
            total += subtotal;
            var subtotalElement = line.querySelector('[data-subtotal]');
            if (subtotalElement) subtotalElement.textContent = formatAriary(subtotal);
        });
        if (totalElement) totalElement.textContent = formatAriary(total);
    }
    if (orderLines) {
        orderLines.addEventListener('input', recalculateOrder);
        recalculateOrder();
    }

    // Catalogue et fiche produit : le prix total suit la quantité saisie.
    document.querySelectorAll('.order-add').forEach(function (form) {
        var input = form.querySelector('[data-quantity-input]');
        var output = form.querySelector('[data-line-total]');
        var unitPrice = parseInt(form.dataset.unitPrice, 10) || 0;

        if (!input || !output) return;

        function refresh() {
            var quantity = parseInt(input.value, 10) || 0;
            if (quantity < 0) quantity = 0;
            output.textContent = formatAriary(quantity * unitPrice);
        }

        input.addEventListener('input', refresh);
        refresh();
    });

document.querySelectorAll('[data-confirm]').forEach(function (button) {
    button.addEventListener('click', function (event) {
        var dialogId = button.dataset.confirm;
        var dialog = document.getElementById(dialogId);

        if (dialog && typeof dialog.showModal === 'function') {
            event.preventDefault();

            var orderIdInput = dialog.querySelector('[name="order_id"]');
            if (orderIdInput) {
                orderIdInput.value = button.dataset.orderId;
            }

            dialog.showModal();
        }
    });
});

    document.querySelectorAll('[data-toast]').forEach(function (button) {
        button.addEventListener('click', function () {
            var toast = document.getElementById('toast');
            if (!toast) return;
            toast.textContent = button.dataset.toast;
            toast.hidden = false;
            window.setTimeout(function () { toast.hidden = true; }, 3500);
        });
    });
}());
