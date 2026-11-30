document.addEventListener('DOMContentLoaded', function () {
    const moneyInputs = Array.from(document.querySelectorAll('[data-money-input]'));
    const numberFormatter = new Intl.NumberFormat('id-ID');

    function formatMoneyInput(input) {
        const cursor = input.selectionStart ?? input.value.length;
        const digitsBeforeCursor = input.value.slice(0, cursor).replace(/\D/g, '').length;
        const digits = input.value.replace(/\D/g, '');
        const formatted = digits ? numberFormatter.format(Number(digits)) : '';
        input.value = formatted;

        let nextCursor = 0;
        let digitsSeen = 0;
        while (nextCursor < formatted.length && digitsSeen < digitsBeforeCursor) {
            if (/\d/.test(formatted[nextCursor])) digitsSeen++;
            nextCursor++;
        }
        input.setSelectionRange(nextCursor, nextCursor);
    }

    moneyInputs.forEach(function (input) {
        formatMoneyInput(input);
        input.addEventListener('input', function () {
            formatMoneyInput(input);
        });
        input.form?.addEventListener('submit', function () {
            input.value = input.value.replace(/\D/g, '');
        });
    });

    const allocationForm = document.querySelector('[data-opening-allocation-form]');
    if (allocationForm) {
        const openingBalanceInput = document.querySelector('[data-opening-balance-input]');
        const allocationInputs = Array.from(allocationForm.querySelectorAll('[data-allocation-input]'));
        const totalOutput = allocationForm.querySelector('[data-allocation-sum]');
        const remainingOutput = allocationForm.querySelector('[data-allocation-remaining]');

        function updateAllocationSummary() {
            const openingValue = openingBalanceInput?.value || allocationForm.dataset.openingTotal || '';
            const openingTotal = Number(openingValue.replace(/\D/g, '') || 0);
            const allocatedTotal = allocationInputs.reduce(function (total, input) {
                return total + Number(input.value.replace(/\D/g, '') || 0);
            }, 0);
            const remaining = openingTotal - allocatedTotal;
            if (totalOutput) totalOutput.textContent = 'Rp ' + numberFormatter.format(allocatedTotal);
            if (remainingOutput) {
                remainingOutput.textContent = remaining === 0
                    ? 'Pembagian sudah sesuai saldo awal.'
                    : remaining > 0
                        ? 'Sisa yang belum dibagi Rp ' + numberFormatter.format(remaining)
                        : 'Nominal melebihi saldo awal Rp ' + numberFormatter.format(Math.abs(remaining));
            }
        }

        allocationInputs.forEach(function (input) {
            input.addEventListener('input', updateAllocationSummary);
        });
        openingBalanceInput?.addEventListener('input', updateAllocationSummary);
        updateAllocationSummary();
    }

    const form = document.querySelector('[data-transaction-form]');
    if (!form) return;

    const categorySelect = form.querySelector('[name="category_id"]');
    const typeInputs = Array.from(form.querySelectorAll('[name="type"]'));
    const amountInput = form.querySelector('[name="amount"]');
    const submitButton = form.querySelector('[type="submit"]');
    const dateInput = form.querySelector('[name="transaction_date"]');
    const budgetWarning = form.querySelector('[data-budget-warning]');
    const categoryLabel = form.querySelector('[data-transaction-category-label]');

    function updateCategories() {
        const selectedType = form.querySelector('[name="type"]:checked')?.value;
        if (categoryLabel) {
            categoryLabel.textContent = selectedType === 'income'
                ? 'Kategori pemasukan dan anggaran tujuan'
                : 'Kategori pengeluaran';
        }
    }

    typeInputs.forEach(function (input) {
        input.addEventListener('change', updateCategories);
    });
    function validateBudget() {
        if (form.querySelector('[name="type"]:checked')?.value !== 'expense') {
            if (amountInput) amountInput.removeAttribute('max');
            if (submitButton) submitButton.disabled = false;
            if (budgetWarning) budgetWarning.hidden = true;
            return;
        }
        const selected = categorySelect.selectedOptions[0];
        const selectedMonth = dateInput?.value.slice(0, 7);
        if (selected?.dataset.month && selectedMonth && selected.dataset.month !== selectedMonth) {
            if (amountInput) amountInput.removeAttribute('max');
            if (submitButton) submitButton.disabled = false;
            if (budgetWarning) {
                budgetWarning.textContent = 'Sisa bulan tersebut akan divalidasi saat transaksi disimpan.';
                budgetWarning.hidden = false;
            }
            return;
        }
        const balance = selected ? Number(selected.dataset.balance || 0) : 0;
        if (amountInput) {
            amountInput.max = String(Math.max(0, balance));
        }
        const amount = Number((amountInput?.value || '').replace(/\D/g, '') || 0);
        const blocked = !selected?.value || balance <= 0 || amount > balance;
        if (submitButton) submitButton.disabled = blocked;
        if (budgetWarning) {
            if (!selected?.value) {
                budgetWarning.textContent = 'Pilih kategori pengeluaran untuk melihat sisa saldonya.';
                budgetWarning.hidden = false;
            } else if (balance <= 0) {
                budgetWarning.textContent = 'Sisa saldo kategori ini Rp0. Pengeluaran tidak dapat dicatat.';
                budgetWarning.hidden = false;
            } else if (amount > balance) {
                budgetWarning.textContent = 'Nominal melebihi sisa kategori Rp' + new Intl.NumberFormat('id-ID').format(balance) + '.';
                budgetWarning.hidden = false;
            } else {
                budgetWarning.hidden = true;
            }
        }
    }
    categorySelect.addEventListener('change', validateBudget);
    amountInput?.addEventListener('input', validateBudget);
    dateInput?.addEventListener('change', validateBudget);
    typeInputs.forEach(function (input) { input.addEventListener('change', validateBudget); });
    updateCategories();
    validateBudget();
});
