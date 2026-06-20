// EASYWAY Panel - global JS

// Auto-dismiss success alerts after 4s
$(function () {
    setTimeout(function () {
        $('.alert-success').fadeOut(500, function () { $(this).alert('close'); });
    }, 4000);

    // Confirm delete buttons
    $(document).on('click', '[data-confirm]', function (e) {
        if (!confirm($(this).data('confirm') || 'Are you sure?')) {
            e.preventDefault();
        }
    });
});
