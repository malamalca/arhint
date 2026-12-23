/**
 * Tasks card on the dashboard and the tasks page: completing, editing and deleting tasks,
 * the filter popup and the task lists (folders) manager.
 */
(function ($) {
    "use strict";

    function csrfToken() {
        return $('meta[name="csrfToken"]').attr("content") || "";
    }

    function post(url, data) {
        return $.ajax({
            type: "POST",
            url: url,
            data: data || {},
            dataType: "json",
            headers: { "X-CSRF-Token": csrfToken(), "Accept": "application/json" }
        });
    }

    // one shared popup for adding/editing tasks and one for the task lists
    var editPopup = null;
    var foldersPopup = null;
    var foldersChanged = false;

    function container(el) {
        return $(el).closest(".tasks-card, .tasks-page");
    }

    /**
     * Reload the card. With replaceAll=false the open filter popup is kept and only the
     * list, the counters and the state of the filter button are replaced.
     */
    function refresh($card, query, replaceAll) {
        if (!$card.length) {
            return;
        }
        if (!$card.hasClass("tasks-card")) {
            refreshPage($card);
            return;
        }
        $card.addClass("is-loading");
        $.ajax({ url: $card.data("card-url"), data: query || {}, dataType: "html" })
            .done(function (html) {
                var $new = $($.parseHTML($.trim(html))).filter(".tasks-card");
                if (!$new.length) {
                    return;
                }
                if (replaceAll) {
                    $card.replaceWith($new);
                    return;
                }
                $(".tasks-card-list", $card).replaceWith($(".tasks-card-list", $new));
                $(".tasks-card-summary", $card).remove();
                $(".tasks-card-summary", $new).insertAfter($(".tasks-card-head", $card));
                $(".tasks-count-total", $card).replaceWith($(".tasks-count-total", $new));
                $(".tasks-add", $card).replaceWith($(".tasks-add", $new));
                var $btn = $(".tasks-filter-toggle", $new);
                $(".tasks-filter-toggle", $card)
                    .toggleClass("is-active", $btn.hasClass("is-active"))
                    .attr("aria-pressed", $btn.attr("aria-pressed"));
            })
            .always(function () {
                $card.removeClass("is-loading");
            });
    }

    /**
     * Counters of open tasks on the dashboard card: the total and the one of each list.
     */
    function updateCount($card) {
        var open = $(".task-item:not(.is-done)", $card).length;
        $(".tasks-count-total", $card).text(open).prop("hidden", open === 0);

        $(".tasks-group", $card).each(function () {
            var groupOpen = $(".task-item:not(.is-done)", this).length;
            var $title = $(".tasks-group-title", this);
            var $count = $(".tasks-count", $title);
            if (!$count.length) {
                $count = $('<span class="tasks-count"></span>').appendTo($title);
            }
            $count.text(groupOpen).prop("hidden", groupOpen === 0);
        });
    }

    /**
     * Reload the counters, the list and the footer of the tasks page (status counts, number of tasks).
     */
    function refreshPage($page) {
        $.ajax({ url: window.location.href, dataType: "html" }).done(function (html) {
            var $new = $("<div>").append($.parseHTML(html));
            $.each(["#panel-counters", "#panel-list", "#panel-footer"], function (i, selector) {
                var $part = $new.find(selector);
                if ($part.length) {
                    $(selector, $page).replaceWith($part);
                }
            });
        });
    }

    function filterQuery($form, reset) {
        if (reset) {
            return { apply: 1 };
        }
        var query = { apply: 1 };
        $.each($form.serializeArray(), function (i, field) {
            query[field.name] = field.value;
        });

        return query;
    }

    function closeFilter($card) {
        $(".tasks-filter", $card).prop("hidden", true);
        $(".tasks-filter-toggle", $card).attr("aria-expanded", "false");
    }

    function openEditPopup(link) {
        if (!editPopup) {
            editPopup = $('<a href="#" hidden></a>').appendTo(document.body);
            editPopup.modalPopup({
                processSubmit: true,
                onBeforeRequest: function () { return editPopup.data("url"); },
                onOpen: function (dialog) { $("#task-title", dialog).trigger("focus"); },
                onJson: function () { refresh(editPopup.data("card")); }
            });
        }
        editPopup.data("url", $(link).attr("href"));
        editPopup.data("card", container(link));
        editPopup.options.url = $(link).attr("href");
        editPopup.options.title = $(link).data("title") || "";
        editPopup.trigger("click");
    }

    // --- completing tasks ----------------------------------------------------------------------
    $(document).on("click", ".task-check", function (e) {
        e.preventDefault();
        var $btn = $(this);
        var $item = $btn.closest(".task-item, .task-row");
        var $card = container(this);
        if ($item.hasClass("is-busy")) {
            return;
        }
        $item.addClass("is-busy").toggleClass("is-done");
        $btn.attr("aria-checked", $item.hasClass("is-done") ? "true" : "false");
        updateCount($card);

        post($btn.data("url"))
            .done(function (data) {
                var done = !!(data && data.completed);
                $item.toggleClass("is-done", done);
                $btn.attr("aria-checked", done ? "true" : "false");
                updateCount($card);
                // the tasks page lists either open or completed tasks: the task leaves the list
                if ($card.hasClass("tasks-page")) {
                    setTimeout(function () {
                        $item.addClass("is-leaving");
                        setTimeout(function () { refreshPage($card); }, 250);
                    }, 600);
                    return;
                }
                // completed tasks are hidden unless the filter shows them
                if (done && $card.hasClass("tasks-card") && !$('input[name="completed"]', $card).prop("checked")) {
                    setTimeout(function () {
                        if (!$item.hasClass("is-done")) {
                            return;
                        }
                        $item.addClass("is-leaving");
                        setTimeout(function () {
                            var $group = $item.closest(".tasks-group");
                            $item.remove();
                            if (!$(".task-item", $group).length) {
                                refresh($card);
                            }
                        }, 250);
                    }, 900);
                }
            })
            .fail(function () {
                $item.toggleClass("is-done");
                $btn.attr("aria-checked", $item.hasClass("is-done") ? "true" : "false");
                updateCount($card);
            })
            .always(function () {
                $item.removeClass("is-busy");
            });
    });

    // --- editing, adding and deleting tasks ----------------------------------------------------
    $(document).on("click", ".tasks-card .task-edit, .tasks-card .tasks-add, .tasks-page .task-edit", function (e) {
        e.preventDefault();
        openEditPopup(this);
    });

    $(document).on("click", ".task-delete", function (e) {
        e.preventDefault();
        var $link = $(this);
        if (!window.confirm($link.data("confirm"))) {
            return;
        }
        var $item = $link.closest(".task-item, .task-row");
        var $card = container(this);
        post($link.attr("href")).done(function () {
            $item.addClass("is-leaving");
            setTimeout(function () { refresh($card); }, 250);
        });
    });

    // --- filter popup --------------------------------------------------------------------------
    $(document).on("click", ".tasks-filter-toggle", function (e) {
        e.stopPropagation();
        var $card = container(this);
        var $filter = $(".tasks-filter", $card);
        var show = $filter.prop("hidden");
        $filter.prop("hidden", !show);
        $(this).attr("aria-expanded", show ? "true" : "false");
    });

    $(document).on("change", ".tasks-filter input, .tasks-filter select", function () {
        var $card = container(this);
        refresh($card, filterQuery($(this).closest("form")));
    });

    $(document).on("click", ".tasks-filter-reset", function (e) {
        e.preventDefault();
        var $card = container(this);
        var $form = $(".tasks-filter", $card);
        $('input[name="due"][value=""]', $form).prop("checked", true);
        $("select", $form).val("");
        $('input[name="completed"]', $form).prop("checked", false);
        refresh($card, filterQuery($form, true));
    });

    $(document).on("submit", ".tasks-filter", function (e) {
        e.preventDefault();
    });

    $(document).on("click", function (e) {
        if (!$(e.target).closest(".tasks-filter, .tasks-filter-toggle").length) {
            $(".tasks-card").each(function () { closeFilter($(this)); });
        }
    });

    $(document).on("keydown", function (e) {
        if (e.key === "Escape") {
            $(".tasks-card").each(function () { closeFilter($(this)); });
        }
    });

    // --- task lists (folders) manager ----------------------------------------------------------
    function reloadFolders() {
        var $content = $(".tasks-folders").closest(".dialog-content");
        $.ajax({ url: foldersPopup.options.url, dataType: "html" }).done(function (html) {
            $content.html(html);
        });
    }

    function saveFolder($row) {
        var $input = $("input", $row);
        var title = $.trim($input.val());
        if (title === "" || title === $input.data("saved")) {
            $input.val($input.data("saved") || "");
            return;
        }
        $row.addClass("is-busy");
        post($row.data("url"), { title: title })
            .done(function () {
                foldersChanged = true;
                if ($row.hasClass("tasks-folder-new")) {
                    reloadFolders();
                } else {
                    $input.data("saved", title);
                    $row.removeClass("is-busy").addClass("is-saved");
                    setTimeout(function () { $row.removeClass("is-saved"); }, 1200);
                }
            })
            .fail(function () {
                $row.removeClass("is-busy").addClass("has-error");
            });
    }

    $(document).on("click", ".tasks-folders-open", function (e) {
        e.preventDefault();
        var $card = container(this);
        if (!foldersPopup) {
            foldersPopup = $('<a href="#" hidden></a>').appendTo(document.body);
            foldersPopup.modalPopup({
                url: $card.data("folders-url"),
                onClose: function () {
                    if (foldersChanged) {
                        foldersChanged = false;
                        refresh($(".tasks-card"), {}, true);
                    }
                }
            });
        }
        foldersPopup.options.title = $card.data("folders-title");
        foldersPopup.trigger("click");
    });

    $(document).on("keydown", ".tasks-folder input", function (e) {
        if (e.key === "Enter") {
            e.preventDefault();
            saveFolder($(this).closest(".tasks-folder"));
        }
    });

    $(document).on("change", ".tasks-folder:not(.tasks-folder-new) input", function () {
        saveFolder($(this).closest(".tasks-folder"));
    });

    $(document).on("click", ".tasks-folder-add", function (e) {
        e.preventDefault();
        saveFolder($(this).closest(".tasks-folder"));
    });

    // reordering: drag the handle on the right of a list
    $(document).on("pointerdown", ".tasks-folder-handle", function (e) {
        if (e.button !== 0) {
            return;
        }
        e.preventDefault();
        var $row = $(this).closest(".tasks-folder");
        var $list = $row.closest(".tasks-folders-list");
        var before = $list.children().map(function () { return $(this).data("id"); }).get().join(",");
        $row.addClass("is-dragging");

        function move(ev) {
            var y = ev.clientY;
            $list.children().not($row).each(function () {
                var rect = this.getBoundingClientRect();
                if (y > rect.top && y < rect.bottom) {
                    if (y < rect.top + rect.height / 2) {
                        $row.insertBefore(this);
                    } else {
                        $row.insertAfter(this);
                    }
                    return false;
                }
            });
        }

        function end() {
            // listeners are on the document: moving the row in the DOM drops pointer capture
            $(document).off(".tasksdrag");
            $row.removeClass("is-dragging");
            var ids = $list.children().map(function () { return $(this).data("id"); }).get();
            if (ids.join(",") !== before) {
                post($list.closest(".tasks-folders").data("reorder-url"), { ids: ids }).done(function () {
                    foldersChanged = true;
                });
            }
        }

        $(document)
            .on("pointermove.tasksdrag", move)
            .on("pointerup.tasksdrag pointercancel.tasksdrag", end);
    });

    $(document).on("click", ".tasks-folder-delete", function (e) {
        e.preventDefault();
        var $btn = $(this);
        if (!window.confirm($btn.data("confirm"))) {
            return;
        }
        post($btn.data("url")).done(function () {
            foldersChanged = true;
            reloadFolders();
        });
    });
})(jQuery);
