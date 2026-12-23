/**
 * Calendar card on the dashboard: the filter popup with the period, the calendar and a mini month
 * grid; a click on a day of the grid shows only the events of that day.
 */
(function ($) {
    "use strict";

    if (window.calendarCardInit) {
        return;
    }
    window.calendarCardInit = true;

    function card(el) {
        return $(el).closest(".calendar-card");
    }

    function closeFilter($card) {
        $(".calendar-filter", $card).prop("hidden", true);
        $(".calendar-filter-toggle", $card).attr("aria-expanded", "false");
    }

    function openFilter($card) {
        $(".calendar-filter", $card).prop("hidden", false);
        $(".calendar-filter-toggle", $card).attr("aria-expanded", "true");
    }

    function shownMonth($card) {
        return $(".calendar-mini", $card).data("month") || null;
    }

    /**
     * Reload the card with the given filter; the filter popup stays open when keepOpen is set.
     */
    function refresh($card, query, keepOpen) {
        $card.addClass("is-loading");
        $.ajax({ url: $card.data("card-url"), data: query, dataType: "html" })
            .done(function (html) {
                var $new = $($.parseHTML($.trim(html))).filter(".calendar-card");
                if (!$new.length) {
                    return;
                }
                $card.replaceWith($new);
                if (keepOpen) {
                    openFilter($new);
                }
            })
            .always(function () {
                $card.removeClass("is-loading");
            });
    }

    function filterQuery($card, changes) {
        var $form = $(".calendar-filter", $card);
        var query = {
            apply: 1,
            range: $('input[name="range"]:checked', $form).val() || "",
            kind: $('select[name="kind"]', $form).val() || "",
            date: $('input[name="date"]', $form).val() || ""
        };
        var month = shownMonth($card);
        if (month) {
            query.month = month;
        }

        return $.extend(query, changes || {});
    }

    $(document).on("click", ".calendar-info", function () {
        var $card = card(this);
        closeFilter($card);
        $(".calendar-copy-status", $card).empty();
        $(".calendar-links", $card)[0].showModal();
    });

    $(document).on("click", ".calendar-copy", async function () {
        var dialog = this.closest("dialog");
        var input = this.closest(".calendar-link-row").querySelector("input");
        var status = dialog.querySelector(".calendar-copy-status");
        try {
            await navigator.clipboard.writeText(input.value);
            status.textContent = dialog.dataset.copied;
        } catch (error) {
            input.focus();
            input.select();
            status.textContent = dialog.dataset.select;
        }
    });

    $(document).on("click", ".calendar-filter-toggle", function (e) {
        e.stopPropagation();
        var $card = card(this);
        if ($(".calendar-filter", $card).prop("hidden")) {
            openFilter($card);
        } else {
            closeFilter($card);
        }
    });

    // another period: the events of the period instead of one day
    $(document).on("change", '.calendar-filter input[name="range"]', function () {
        var $card = card(this);
        refresh($card, filterQuery($card, { date: "" }), true);
    });

    $(document).on("change", '.calendar-filter select[name="kind"]', function () {
        var $card = card(this);
        refresh($card, filterQuery($card), true);
    });

    // one day of the mini grid; a click on the selected day shows the period again
    $(document).on("click", ".calendar-mini-day", function (e) {
        e.preventDefault();
        var $card = card(this);
        var date = $(this).hasClass("is-selected") ? "" : $(this).data("date");
        refresh($card, filterQuery($card, { date: date, month: String($(this).data("date")).substring(0, 7) }), false);
    });

    $(document).on("click", ".calendar-mini-nav", function (e) {
        e.preventDefault();
        var $card = card(this);
        var $mini = $(".calendar-mini", $card);
        $.ajax({ url: $card.data("month-url") + "?" + $(this).data("query"), dataType: "html" })
            .done(function (html) {
                var $new = $($.parseHTML($.trim(html))).filter(".calendar-mini");
                if ($new.length) {
                    $mini.replaceWith($new);
                }
            });
    });

    $(document).on("click", ".calendar-filter-reset", function (e) {
        e.preventDefault();
        var $card = card(this);
        refresh($card, { apply: 1 }, false);
    });

    $(document).on("submit", ".calendar-filter", function (e) {
        e.preventDefault();
    });

    $(document).on("click", function (e) {
        if (!$(e.target).closest(".calendar-filter, .calendar-filter-toggle").length) {
            $(".calendar-card").each(function () { closeFilter($(this)); });
        }
    });

    $(document).on("keydown", function (e) {
        if (e.key === "Escape") {
            $(".calendar-card").each(function () { closeFilter($(this)); });
        }
    });
})(jQuery);
