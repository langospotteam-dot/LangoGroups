document.addEventListener('DOMContentLoaded', function () {

    // ── Quiz role assignment: live role-tag display ───────────────────────────
    document.querySelectorAll('.quiz-role-select').forEach(function (select) {
        const range      = select.dataset.range;
        const container  = select.closest('td').querySelector('.selected-roles');
        const rangeLabel = document.getElementById('label-' + range);

        // Store the original label text so we can restore it when nothing is selected
        if ( rangeLabel ) {
            rangeLabel.dataset.original = rangeLabel.textContent;
        }

        select.addEventListener('change', function () {
            const selected = Array.from(select.selectedOptions).map(function (o) {
                return { value: o.value, text: o.text };
            });

            // Rebuild tag list
            container.innerHTML = '';
            selected.forEach(function (o) {
                const span        = document.createElement('span');
                span.className    = 'role-tag';
                span.dataset.role = o.value;
                span.textContent  = o.text;
                container.appendChild(span);
            });

            // Update the row label to show selected role names
            if ( rangeLabel ) {
                rangeLabel.textContent = selected.length
                    ? selected.map(o => o.text).join(', ')
                    : (rangeLabel.dataset.original || '');
            }

            // Collapse the <select> after picking — tags are the visual state
            select.querySelectorAll('option').forEach(o => { o.selected = false; });
        });
    });

    // ── Update user roles button (only present on the Roles page) ────────────
    const updateBtn = document.getElementById('lg-update-roles');
    if ( ! updateBtn ) return;

    updateBtn.addEventListener('click', function () {
        updateBtn.disabled = true;

        jQuery.post(
            lg_quiz_data.ajaxurl,
            { action: 'lg_update_user_roles', nonce: lg_quiz_data.nonce },
            function (response) {
                if ( response.success ) {
                    alert(response.data.message);
                    location.reload();
                } else {
                    alert('Error: ' + (response.data ? response.data.message : 'Unknown error'));
                    updateBtn.disabled = false;
                }
            },
            'json'
        ).fail(function (xhr) {
            alert('Error updating user roles: ' + xhr.statusText);
            updateBtn.disabled = false;
        });
    });
});
