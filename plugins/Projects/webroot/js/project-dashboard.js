// Popups, menus and the status of the project page (templates/Projects/view.php).
$(function () {
    var $page = $('.project-dashboard');
    if (!$page.length) return;

    // A form with data-reload answers with json when it is saved; the others submit and return to the page.
    $page.find('.project-popup').each(function () {
        var $link = $(this);
        var next = $link.data('next');
        $link.modalPopup({
            title: $('<span>').text($link.data('title')).html(),
            processSubmit: !!$link.data('reload'),
            onJson: function (data) {
                var saved = typeof data === 'object' ? data : JSON.parse(data);
                if (next && saved.id) {
                    window.location.href = next.replace('__ID__', saved.id);
                } else {
                    window.location.reload();
                }
            },
            onOpen: function (popup) {
                $($link.data('focus'), popup).first().focus();
            },
        });
    });

    M.Dropdown.init($page.find('.project-menu').get(), { coverTrigger: false, constrainWidth: false });

    $('#project-status').on('change', function () {
        this.form.submit();
    });

    // Links from the time of the tabs, and returns from the forms, name the panel in the query.
    var panel = new URLSearchParams(window.location.search).get('tab');
    var target = panel && !window.location.hash &&
        document.getElementById('project-' + (panel === 'authorities' ? 'procedures' : panel));
    if (target) {
        target.scrollIntoView();
    }
});
