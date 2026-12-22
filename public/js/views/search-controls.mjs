// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

export function bindControls($frmSearch, $resContent, actions, on) {
    const $favBtn = $frmSearch.find(".icon-searchfav");
    const $rpp = $frmSearch.find("#rpp");
    const $txtSlider = $frmSearch.find("#txt-slider");
    const $tagsSelect = $frmSearch.find("#tags")[0];
    const $tagsBar = $frmSearch.find(".search-filters-tags");
    const $showFilter = $frmSearch.find(".show-filter");
    const $selectedTagsWrap = $frmSearch.find("#search-selected-tags");
    const lang = (typeof sysPassApp !== "undefined" && sysPassApp.config && sysPassApp.config.LANG) || {};

    const syncSliderReadout = function () {
        if ($rpp.length > 0 && $txtSlider.length > 0) {
            $txtSlider.text($rpp.val());
        }
    };

    const getSelectedTags = function () {
        const items = [];
        if (!$tagsSelect) {
            return items;
        }

        const findOptionText = function (key) {
            if ($tagsSelect.options) {
                for (let i = 0; i < $tagsSelect.options.length; i += 1) {
                    const opt = $tagsSelect.options[i];
                    if (opt && String(opt.value) === key && opt.textContent) {
                        return opt.textContent.trim();
                    }
                }
            }
            return "";
        };

        if ($tagsSelect.selectize && Array.isArray($tagsSelect.selectize.items)) {
            $tagsSelect.selectize.items.forEach(function (val) {
                const key = String(val);
                if (key === "") {
                    return;
                }
                const optData = $tagsSelect.selectize.options && $tagsSelect.selectize.options[key];
                let label = "";
                if (optData) {
                    if (optData.name) {
                        label = String(optData.name);
                    } else if (optData.text) {
                        label = String(optData.text);
                    }
                }
                if (!label) {
                    label = findOptionText(key);
                }
                items.push({id: key, label: label || key});
            });
            return items;
        }

        if ($tagsSelect.options) {
            Array.prototype.forEach.call($tagsSelect.options, function (opt) {
                if (opt.selected && opt.value !== "") {
                    items.push({id: String(opt.value), label: (opt.textContent || "").trim() || String(opt.value)});
                }
            });
        }

        return items;
    };

    const syncSelectedTags = function (forceClear) {
        const tags = forceClear === true ? [] : getSelectedTags();
        $showFilter.toggleClass("is-active", tags.length > 0);

        if ($selectedTagsWrap.length === 0) {
            return;
        }

        $selectedTagsWrap.empty();
        const removePattern = $selectedTagsWrap.attr("data-remove-label") || "Remove tag %s";

        tags.forEach(function (tag) {
            const ariaLabel = removePattern.replace("%s", tag.label);
            const $chip = $("<button type=\"button\" class=\"sp-selected-tag\"></button>")
                .attr("data-tag-id", tag.id)
                .attr("aria-label", ariaLabel);
            const $label = $("<span class=\"sp-selected-tag__label\"></span>").text(tag.label);
            const $close = $("<i class=\"material-icons sp-selected-tag__remove\" aria-hidden=\"true\"></i>").text("close");
            $chip.append($label).append($close);
            $selectedTagsWrap.append($chip);
        });
    };

    on($rpp, "input change", syncSliderReadout);

    on($frmSearch.find(".sp-search-create"), "click", function () {
        const $btn = $(this);
        sysPassApp.actions.getContent({r: $btn.data("route")}, $btn.data("view"));
    });

    on($frmSearch, "reset", function () {
        const $icon = $favBtn.find("i");
        const favLabel = lang[52] || "Show Favorites";
        $icon.removeClass("sp-color-text--warning");
        if ($icon.hasClass("material-icons")) {
            $icon.text("star_border");
        }
        $favBtn
            .removeClass("is-active")
            .attr("aria-pressed", "false");
        $frmSearch.find('.mdl-tooltip[for="btn-favorite"]').text(favLabel);
        $frmSearch.find("input[name='searchfav']").val(0);
        $frmSearch.find("input[name='gsearch']").val(0);
        $frmSearch.find("label.mdl-switch").each(function () {
            if (this.MaterialSwitch && typeof this.MaterialSwitch.off === "function") {
                this.MaterialSwitch.off();
            }
            $(this).removeClass("is-checked");
        });
        if ($rpp[0] && $rpp[0].MaterialSlider && typeof $rpp[0].MaterialSlider.change === "function") {
            $rpp[0].MaterialSlider.change($rpp.val());
        }
        syncSliderReadout();
        syncSelectedTags(true);
    });

    if ($tagsSelect) {
        on($($tagsSelect), "change", function () {
            syncSelectedTags();
        });
    }

    on($selectedTagsWrap, "click", ".sp-selected-tag", function () {
        const tagId = String($(this).data("tag-id"));
        const focusedIndex = this.ownerDocument?.activeElement === this
            ? Array.prototype.indexOf.call($selectedTagsWrap.find(".sp-selected-tag"), this)
            : -1;
        if ($tagsSelect && $tagsSelect.selectize) {
            $tagsSelect.selectize.removeItem(tagId, false);
        } else if ($tagsSelect && $tagsSelect.options) {
            Array.prototype.forEach.call($tagsSelect.options, function (opt) {
                if (String(opt.value) === tagId) {
                    opt.selected = false;
                }
            });
            $($tagsSelect).trigger("change");
        }
        syncSelectedTags();

        if (focusedIndex >= 0) {
            const chips = $selectedTagsWrap.find(".sp-selected-tag");
            const nextFocus = chips[Math.min(focusedIndex, chips.length - 1)] || $showFilter[0];
            nextFocus?.focus();
        }
    });

    on($favBtn, "click", function () {
        const $btn = $(this);
        const $icon = $btn.find("i");
        const $searchfav = $frmSearch.find("input[name='searchfav']");

        if ($searchfav.val() == 0) {
            const favLabel = lang[53] || "Display All";
            $icon.removeClass("sp-color-text--warning").text("star");
            $btn
                .addClass("is-active")
                .attr("aria-pressed", "true");
            $frmSearch.find('.mdl-tooltip[for="btn-favorite"]').text(favLabel);

            $searchfav.val(1);
        } else {
            const favLabel = lang[52] || "Show Favorites";
            $icon.removeClass("sp-color-text--warning").text("star_border");
            $btn
                .removeClass("is-active")
                .attr("aria-pressed", "false");
            $frmSearch.find('.mdl-tooltip[for="btn-favorite"]').text(favLabel);

            $searchfav.val(0);
        }

        $frmSearch.submit();
    });

    const checkFavorite = function ($obj) {
        const $icon = $obj.find("i.material-icons");
        const $targetIcon = $icon.length > 0 ? $icon : $obj;
        const isOn = $obj.data("status") === "on";
        const label = isOn ? (lang[50] || "Delete Favorite") : (lang[49] || "Mark as Favorite");

        if (isOn) {
            $targetIcon.addClass("sp-color-text--warning").text("star");
            $obj
                .attr("aria-pressed", "true")
                .attr("aria-label", label);
        } else {
            $targetIcon.removeClass("sp-color-text--warning").text("star_border");
            $obj
                .attr("aria-pressed", "false")
                .attr("aria-label", label);
        }

        const favId = $obj.attr("id");
        if (favId) {
            $resContent.find(`.mdl-tooltip[for="${favId}"]`).text(label);
        }
    };

    on($resContent, "click", "#data-search-header .sp-sort-label", function () {
        const $this = $(this);
        $this.closest("li").find("a, .sp-sort-label").addClass("filterOn");

        actions.sort($this);
    });
    on($resContent, "click", "#search-rows .icon-favorite", function () {
        const $this = $(this);
        const id = $this.attr("id");

        actions.saveFavorite($this, function () {
            // A search may have replaced the row while the write was pending.
            const $current = id ? $resContent.find(`#${id}`) : $this;
            if ($current.length) {
                $current.data("status", $this.data("status"));
                checkFavorite($current);
            }
        });
    });
    on($resContent, "click", "#search-rows .tag", function () {
        if ($tagsSelect && $tagsSelect.selectize) {
            $tagsSelect.selectize.addItem($(this).data("tag-id"), false);
            syncSelectedTags();
        }
    });
    on($resContent, "click", ".sp-empty-reset", function () {
        $frmSearch.find("#btn-reset").trigger("click");
    });

    const setShowFilterState = function (expanded) {
        const $chevron = $showFilter.find(".sp-filter-toggle__chevron");
        const $iconTarget = $chevron.length > 0 ? $chevron : $showFilter.find("i.material-icons");
        const glyph = expanded ? $showFilter.data("icon-up") : $showFilter.data("icon-down");

        if ($iconTarget.length > 0) {
            $iconTarget.text(glyph);
        } else {
            $showFilter.text(glyph);
        }

        $showFilter.attr("aria-expanded", expanded ? "true" : "false");
    };

    on($showFilter, "click", function () {
        if ($tagsBar.is(":hidden")) {
            $tagsBar.show();
            setShowFilterState(true);
        } else {
            $tagsBar.hide();
            setShowFilterState(false);
        }
    });

    syncSelectedTags();

    if ($showFilter.data("show") === 1) {
        $showFilter.trigger("click");
    }
}
