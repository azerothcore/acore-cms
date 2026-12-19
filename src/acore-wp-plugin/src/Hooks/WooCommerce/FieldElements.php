<?php

namespace ACore\Hooks\WooCommerce;

use ACore\Manager\ACoreServices;

class FieldElements {

    /**
     * The character dropdown. $blockedReason (optional): function ($character) returning why that character can't
     * use the service, or null - such characters are greyed out (not selectable). The caller lists them with the
     * reason (blockedCharacterRows).
     */
    public static function charList($username, $deleted = false, ?callable $blockedReason = null): void {
        $ACoreSrv = ACoreServices::I();
        $accRepo = $ACoreSrv->getAccountRepo();
        $charRepo = $ACoreSrv->getCharactersRepo();

        $account = $accRepo->findOneByUsername($username);
        if (!$account) {
          // if the account does not exist in the core database
          self::loginPrompt();
          self::disableAddToCart();
          return;
        }

        $accountId = $account->getId();
        $characters = $charRepo->findByAccount($accountId);
        $deletedCharacters = $charRepo->findByDeleteInfos_Account($accountId);
        $charBanRepo = $ACoreSrv->getCharactersBannedRepo();
        $accBanRepo = $ACoreSrv->getAccountBannedRepo();

        if ($accBanRepo->isActiveById($accountId)) {
            echo '<br><br><span style="color: #ff7961;">Your account is banned!</span><br>';
            self::disableAddToCart();
            return;
        }

        if ($deleted && count($deletedCharacters) == 0) {
            echo '<br><span style="color: red;">You have no deleted characters to restore.</span><br><br><br>';
            self::disableAddToCart();
            return;
        }

        if (!$deleted && (!$characters || count($characters) == 0)) {
            echo '<br><span style="color: red;">You have to create a character in-game to use this service</span><br><br><br>';
            self::disableAddToCart(true);
            return;
        }

        $bannedChars = array();

        // the characters to choose from: banned ones are listed separately, the ones that can't use this service
        // ($blockedReason) are greyed out, and the first one that can is selected
        $blocked = array();
        $options = array();
        $firstChar = null;
        foreach (($deleted ? $deletedCharacters : $characters) as $character) {
            if (!$deleted && $charBanRepo->isActiveByGuid($character->getGuid())) {
                $bannedChars[] = $character->getName();
                continue;
            }
            if ($deleted) {
                $label = $character->getDeletedName() . ' (' . $character->getLevel() . ')';
                if ($character->getDeleteDateFormatted() !== '') {
                    $label .= ' (' . $character->getDeleteDateFormatted() . ')';
                }
            } else {
                $label = $character->getName();
            }
            $reason = (!$deleted && $blockedReason !== null) ? $blockedReason($character) : null;
            if ($reason !== null) {
                $blocked[$character->getGuid()] = $reason;
            } elseif ($firstChar === null) {
                $firstChar = $character;
            }
            $options[] = [$character, $label, $reason !== null];
        }
        ?>
        <br>
        <br>
        <label id="acore_char_sel_label" for="acore_char_sel">Select the character: </label>
        <br>
        <select id="acore_char_sel" class="acore_char_sel" name="acore_char_sel" style="display: none;" aria-hidden="true" tabindex="-1">
            <?php
            if ($firstChar === null) {
                echo '<option value="" selected disabled></option>';
            }
            foreach ($options as [$character, $label, $isBlocked]) {
                echo '<option value="' . esc_attr($character->getGuid()) . '" data-charicon="' . esc_url($character->getCharIconUrl()) . '" data-classicon="' . esc_url($character->getClassIconUrl()) . '"'
                    . ($isBlocked ? ' disabled' : '') . ($firstChar && $firstChar->getGuid() == $character->getGuid() ? ' selected' : '') . '>'
                    . esc_html($label) . ($isBlocked ? ' (' . esc_html__('not possible', 'acore-wp-plugin') . ')' : '') . '</option>';
            }
            // Lets the 3D viewer show the product alone; adding to the cart refuses guid 0, so buying still needs a character.
            if (!$deleted && ModelViewer::usesCharacterSelect()) {
                echo '<option value="0" data-preview-only="1">' . esc_html__('No character (preview only)', 'acore-wp-plugin') . '</option>';
            }
            ?>
        </select>
        <?php self::charPicker($options, $firstChar, !$deleted && ModelViewer::usesCharacterSelect()); ?>
        <br>
        <br>
        <?php
        if ($firstChar === null) {
            echo '<p style="color: #ff7961;">' . esc_html__('None of your characters can use this service.', 'acore-wp-plugin') . '</p>';
            self::disableAddToCart(true);
        }
        if ($bannedChars) {
            echo "Some characters in your account are banned: <br>";
            echo implode(",", $bannedChars) . "<br>";
        }
    }

    /**
     * The service can't be bought (no account / character): grey out the product form's "Add to cart" button.
     * The cart validation refuses it anyway; this only saves a pointless click.
     * $giftAllowed: the buyer may still gift the service (CharChange's gift field), so the button comes back while a
     * recipient is filled in; the cart validation accepts a gift without a character of the buyer's own.
     */
    private static function disableAddToCart(bool $giftAllowed = false): void {
        ?>
        <?php // no data-cfasync: this uses jQuery, which Cloudflare Rocket Loader defers as well ?>
        <script>
            (function (script) {
                const form = (script && script.closest("form.cart")) || document.querySelector("form.cart");
                if (!form) {
                    return;
                }
                const giftAllowed = <?= $giftAllowed ? 'true' : 'false' ?>;
                function update() {
                    const button = form.querySelector(".single_add_to_cart_button") || form.querySelector('button[type="submit"]');
                    if (!button) {
                        return;
                    }
                    const gift = giftAllowed && form.querySelector(".acore-gift-service .acore_char_dest");
                    const blocked = !(gift && gift.value.trim() !== "");
                    button.disabled = blocked;
                    button.setAttribute("aria-disabled", blocked ? "true" : "false");
                    button.style.opacity = blocked ? "0.5" : "";
                    button.style.cursor = blocked ? "not-allowed" : "";
                }
                function start() {
                    update();
                    if (giftAllowed) {
                        // the gift field clears a recipient the browser restored on reload in its own jQuery ready
                        // handler, which runs after this one: check again once it has
                        if (window.jQuery) {
                            jQuery(() => setTimeout(update, 0));
                        }
                        form.addEventListener("input", update);
                        // the gift toggle and a variation change clear the recipient without an input event
                        form.addEventListener("click", () => setTimeout(update, 0));
                        if (window.jQuery) {
                            jQuery(form).on("found_variation reset_data", () => setTimeout(update, 0));
                        }
                    }
                }
                // this runs from a hook printed before WooCommerce's button: wait until the form is complete
                if (document.readyState === "loading") {
                    document.addEventListener("DOMContentLoaded", start);
                } else {
                    start();
                }
            })(document.currentScript);
        </script>
        <?php
    }

    /**
     * The character dropdown as the characters list shows them: race and class icons with their faction / class
     * borders, the name and the level. It drives the hidden #acore_char_sel select (value + change event), so the form
     * and any code listening to the select keep working. $options: [character, label, blocked] from charList().
     * $previewOnly adds the 3D viewer's "No character (preview only)" choice (value 0).
     */
    private static function charPicker(array $options, $selected, bool $previewOnly = false): void {
        $item = function ($character, $label, $isBlocked) {
            return '<span class="acore-char-picker-item">'
                . self::charIconsHtml($character->getRace(), $character->getClass(), $character->getCharIconUrl(), $character->getClassIconUrl(), 24)
                . '<span class="acore-char-picker-name">' . esc_html($label) . '</span>'
                . ($isBlocked ? '<span class="acore-char-picker-note">' . esc_html__('not possible', 'acore-wp-plugin') . '</span>' : '')
                . '<span class="acore-char-picker-level">' . esc_html(sprintf(__('Level %d', 'acore-wp-plugin'), $character->getLevel())) . '</span>'
                . '</span>';
        };
        static $styled = false;
        if (!$styled) {
            $styled = true;
            ?>
            <style>
                /* Transparent over the page like the 3D viewer's race / gender selects (web/assets/icon-select), with the
                   page's own text color. The selectors repeat .acore-char-picker to beat the theme's button styles. */
                .acore-char-picker { position: relative; display: inline-block; width: 340px; max-width: 100%; }
                .acore-char-picker .acore-char-picker-btn,
                .acore-char-picker .acore-char-picker-btn:hover,
                .acore-char-picker .acore-char-picker-btn:focus,
                .acore-char-picker .acore-char-picker-btn:active { display: flex; align-items: center; gap: 8px; width: 100%; min-height: 44px;
                    padding: 6px 10px; margin: 0; background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer;
                    border: 1px solid rgba(128, 128, 128, 0.6); border: 1px solid color-mix(in srgb, currentColor 50%, transparent); border-radius: 3px; box-shadow: none;
                    text-transform: none; letter-spacing: normal; }
                .acore-char-picker .acore-char-picker-btn:hover { border-color: currentColor; }
                .acore-char-picker .acore-char-picker-btn:focus-visible { outline: 2px solid currentColor; outline-offset: 1px; }
                .acore-char-picker-current { display: block; flex: 1; min-width: 0; }
                .acore-char-picker-caret { flex: none; width: 0; height: 0; margin-left: 0.25em; align-self: center;
                    border: 0.3em solid transparent; border-bottom: 0; border-top-color: currentColor; }
                /* The open list covers page content, so it gets the page's background, slightly see-through (set by the script). */
                .acore-char-picker-list { position: absolute; z-index: 100; left: 0; right: 0; top: calc(100% + 2px); margin: 0; padding: 4px;
                    list-style: none; max-height: 340px; overflow-y: auto; color: inherit;
                    background-color: var(--acore-char-picker-backdrop, rgba(128, 128, 128, 0.85));
                    -webkit-backdrop-filter: blur(6px); backdrop-filter: blur(6px);
                    border: 1px solid rgba(128, 128, 128, 0.6); border: 1px solid color-mix(in srgb, currentColor 50%, transparent);
                    border-radius: 3px; box-shadow: var(--acore-shadow, 0 6px 20px rgba(0, 0, 0, 0.25)); }
                .acore-char-picker-list[hidden] { display: none; }
                .acore-char-picker-list li { margin: 0 0 4px; padding: 4px 8px; border-radius: 3px; cursor: pointer; list-style: none; }
                .acore-char-picker-list li:last-child { margin-bottom: 0; }
                /* the selected row stays darker than the hovered / focused one; the fallbacks are for browsers without color-mix() */
                .acore-char-picker-list li:hover, .acore-char-picker-list li:focus { background: rgba(128, 128, 128, 0.15);
                    background: color-mix(in srgb, currentColor 10%, transparent); outline: none; }
                .acore-char-picker-list li[aria-selected="true"] { background: rgba(128, 128, 128, 0.3);
                    background: color-mix(in srgb, currentColor 22%, transparent); }
                .acore-char-picker-list li:focus-visible { outline: 2px solid currentColor; outline-offset: 1px; }
                .acore-char-picker-list li[aria-disabled="true"] { opacity: 0.45; cursor: not-allowed; }
                .acore-char-picker-item { display: flex; align-items: center; gap: 8px; min-width: 0; }
                .acore-char-picker-name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
                .acore-char-picker-note { font-size: 0.8em; color: #ff7961; white-space: nowrap; }
                .acore-char-picker-level { margin-left: auto; padding-left: 8px; font-size: 0.85em; opacity: 0.75; white-space: nowrap; }
            </style>
            <?php
        }
        ?>
        <div class="acore-char-picker" id="acore_char_picker">
            <button type="button" class="acore-char-picker-btn" aria-haspopup="listbox" aria-expanded="false" aria-labelledby="acore_char_sel_label">
                <span class="acore-char-picker-current">
                    <?php
                    if ($selected) {
                        // the label charList() built (a deleted character's name is in deleteInfos_Name, not name)
                        $selectedLabel = $selected->getName();
                        foreach ($options as [$character, $label]) {
                            if ($character->getGuid() == $selected->getGuid()) {
                                $selectedLabel = $label;
                                break;
                            }
                        }
                        echo $item($selected, $selectedLabel, false);
                    } else {
                        echo '<span class="acore-char-picker-item"><span class="acore-char-picker-note">' . esc_html__('No character can use this service', 'acore-wp-plugin') . '</span></span>';
                    }
                    ?>
                </span>
                <span class="acore-char-picker-caret" aria-hidden="true"></span>
            </button>
            <ul class="acore-char-picker-list" role="listbox" aria-labelledby="acore_char_sel_label" hidden>
                <?php foreach ($options as [$character, $label, $isBlocked]) {
                    $isSelected = $selected && $selected->getGuid() == $character->getGuid();
                    echo '<li role="option" tabindex="-1" data-value="' . esc_attr($character->getGuid()) . '"'
                        . ' aria-selected="' . ($isSelected ? 'true' : 'false') . '"' . ($isBlocked ? ' aria-disabled="true"' : '')
                        . ' style="' . esc_attr(\ACore\Utils\AcoreCharColors::rowStyle($character->getClass(), $character->getRace())) . '">'
                        . $item($character, $label, $isBlocked) . '</li>';
                }
                if ($previewOnly) {
                    echo '<li role="option" tabindex="-1" data-value="0" aria-selected="false"><span class="acore-char-picker-item">'
                        . '<span class="acore-char-picker-name">' . esc_html__('No character (preview only)', 'acore-wp-plugin') . '</span></span></li>';
                } ?>
            </ul>
        </div>
        <?php // data-cfasync: Cloudflare Rocket Loader would otherwise defer this script, it needs no other script ?>
        <script data-cfasync="false">
            (function () {
                const select = document.getElementById("acore_char_sel");
                const picker = document.getElementById("acore_char_picker");
                if (!select || !picker) {
                    return;
                }
                const button = picker.querySelector(".acore-char-picker-btn");
                const list = picker.querySelector(".acore-char-picker-list");
                const items = Array.from(list.querySelectorAll("li"));
                const enabled = () => items.filter((li) => li.getAttribute("aria-disabled") !== "true");

                function render() {
                    items.forEach((li) => li.setAttribute("aria-selected", li.dataset.value === select.value ? "true" : "false"));
                    const current = items.find((li) => li.dataset.value === select.value);
                    if (current) {
                        const copy = current.querySelector(".acore-char-picker-item").cloneNode(true);
                        copy.querySelectorAll(".acore-char-picker-note").forEach((note) => note.remove());
                        picker.querySelector(".acore-char-picker-current").replaceChildren(copy);
                    }
                }
                const probe = document.createElement("canvas").getContext("2d", { willReadFrequently: true });
                // any CSS color (rgb, hsl, oklch, ...) as [r, g, b, a], 0-255
                function rgba(color) {
                    probe.clearRect(0, 0, 1, 1);
                    probe.fillStyle = "#000";
                    probe.fillStyle = color;
                    probe.fillRect(0, 0, 1, 1);
                    return Array.from(probe.getImageData(0, 0, 1, 1).data);
                }
                const luma = ([r, g, b]) => 0.299 * r + 0.587 * g + 0.114 * b;
                // The open list's background: the first opaque background behind the picker, so it matches the page.
                // See-through ones (a dark panel over the page) are skipped, they'd make the list too transparent. If
                // that color doesn't contrast with the text (a dark panel over a white body) or there's none (a
                // background image only), a plain dark or light surface, whichever the text reads on. null when the
                // browser blocks canvas reads (Tor, resistFingerprinting): the CSS grey fallback is used.
                function listBackground() {
                    // Brave changes the read a little, which is fine
                    if (luma(rgba("#000")) > 8) {
                        return null;
                    }
                    const text = luma(rgba(getComputedStyle(picker).color));
                    let surface = text > 128 ? [17, 17, 17] : [255, 255, 255];
                    for (let el = picker.parentElement; el; el = el.parentElement) {
                        const color = rgba(getComputedStyle(el).backgroundColor);
                        if (color[3] === 255) {
                            if (Math.abs(luma(color) - text) >= 100) {
                                surface = color;
                            }
                            break;
                        }
                    }
                    return `rgba(${surface[0]}, ${surface[1]}, ${surface[2]}, 0.85)`;
                }
                function open(show) {
                    if (show) {
                        const background = listBackground();
                        if (background) {
                            list.style.setProperty("--acore-char-picker-backdrop", background);
                        }
                    }
                    list.hidden = !show;
                    button.setAttribute("aria-expanded", show ? "true" : "false");
                    if (show) {
                        (items.find((li) => li.dataset.value === select.value) || enabled()[0] || list).focus();
                    }
                }
                function choose(li) {
                    if (!li || li.getAttribute("aria-disabled") === "true") {
                        return;
                    }
                    if (select.value !== li.dataset.value) {
                        select.value = li.dataset.value;
                        select.dispatchEvent(new Event("change", { bubbles: true }));
                    }
                    open(false);
                    button.focus();
                }

                button.addEventListener("click", () => open(list.hidden));
                list.addEventListener("click", (event) => choose(event.target.closest("li")));
                list.addEventListener("keydown", (event) => {
                    const choices = enabled();
                    const index = choices.indexOf(document.activeElement);
                    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
                        event.preventDefault();
                        const next = choices[(index + (event.key === "ArrowDown" ? 1 : -1) + choices.length) % choices.length];
                        if (next) next.focus();
                    } else if (event.key === "Enter" || event.key === " ") {
                        event.preventDefault();
                        choose(document.activeElement.closest("li"));
                    } else if (event.key === "Escape" || event.key === "Tab") {
                        open(false);
                        if (event.key === "Escape") button.focus();
                    }
                });
                button.addEventListener("keydown", (event) => {
                    if (event.key === "ArrowDown" || event.key === "ArrowUp") {
                        event.preventDefault();
                        open(true);
                    }
                });
                document.addEventListener("click", (event) => {
                    if (!picker.contains(event.target)) open(false);
                });
                select.addEventListener("change", render);
            })();
        </script>
        <?php
    }

    /**
     * Characters that can't use a service: race icon, class icon, name, then the reason.
     * $reasons: guid => reason (several reasons for one character can be passed as an array).
     */
    /**
     * A character's race and class icons with the same borders as the characters list: faction color around the race,
     * class color around the class (the classes are the ones main.css / the dark mode use, the borders are inline here
     * because main.css isn't loaded on product pages). $classId 0 = race icon only, $raceIcon = icon URL override.
     */
    public static function charIconsHtml(int $raceId, int $classId, string $raceIcon, string $classIcon = '', int $size = 24): string {
        $vars = \ACore\Utils\AcoreCharColors::iconVars($classId, $raceId);
        $img  = 'width: ' . $size . 'px; height: ' . $size . 'px; display: inline-block; vertical-align: middle; transform: translateZ(0); border: 3px solid; border-radius: 4px; box-sizing: content-box;';
        $html = '<span class="acore-char-meta" style="' . esc_attr($vars) . ' display: inline-flex; align-items: center; gap: 4px;">'
            . '<img class="race-icon" src="' . esc_url($raceIcon) . '" alt="' . esc_attr(\ACore\Utils\AcoreCharColors::getRaceName($raceId)) . '"'
            . ' title="' . esc_attr(\ACore\Utils\AcoreCharColors::getRaceName($raceId)) . '" style="' . $img . ' border-color: var(--faction-color);">';
        if ($classId && $classIcon !== '') {
            $html .= '<img class="class-icon" src="' . esc_url($classIcon) . '" alt="' . esc_attr(\ACore\Utils\AcoreCharColors::getClassName($classId)) . '"'
                . ' title="' . esc_attr(\ACore\Utils\AcoreCharColors::getClassName($classId)) . '" style="' . $img . ' border-color: var(--cls-light);">';
        }
        return $html . '</span>';
    }

    /**
     * Dark see-through background of the product page's info boxes (races table, "Not possible for:", "Included:"), so
     * they stay readable over the theme's background image. A theme that defines --acore-surface / --acore-text (the
     * ACore Development theme, light and dark) gets its own colors instead. The text color is set too: a light theme's
     * dark text would be unreadable on the dark background.
     */
    public static function panelBackground(): void {
        static $styled = false;
        if ($styled) {
            return;
        }
        $styled = true;
        echo '<style>
            .acore-service-includes, .acore-char-blocked, .acore-char-races { background-color: var(--acore-surface, rgba(0, 0, 0, .7)); color: var(--acore-text, #fff); }
        </style>';
    }

    public static function blockedCharacterRows($characters, array $reasons): void {
        self::panelBackground();
        static $styled = false;
        if (!$styled) {
            $styled = true;
            echo '<style>
                .acore-char-blocked { margin: 0.75em 0 1.25em; padding: 12px 16px; max-width: 760px; border: 1px solid rgba(255, 121, 97, 0.3);
                    border-left: 4px solid #ff7961; border-radius: 6px; }
                .acore-char-blocked-title { margin: 0 0 10px; font-weight: 600; color: #ff7961; }
                .acore-char-blocked-grid { display: grid; grid-template-columns: auto auto 1fr; column-gap: 12px; row-gap: 10px; align-items: center; }
                .acore-char-blocked-row { display: contents; }
                .acore-char-blocked-name { font-weight: 600; white-space: nowrap; }
                .acore-char-blocked-reason { font-size: 0.92em; line-height: 1.4; opacity: 0.85; }
                .acore-char-blocked-reason div + div { margin-top: 2px; }
                @media (max-width: 520px) {
                    .acore-char-blocked-grid { grid-template-columns: auto 1fr; }
                    .acore-char-blocked-reason { grid-column: 1 / -1; margin: -6px 0 4px; }
                }
            </style>';
        }
        echo '<div class="acore-char-blocked"><p class="acore-char-blocked-title">&#10008; ' . esc_html__('Not possible for:', 'acore-wp-plugin') . '</p>'
            . '<div class="acore-char-blocked-grid">';
        foreach ($characters as $character) {
            if (empty($reasons[$character->getGuid()])) {
                continue;
            }
            $lines = array_map(function ($reason) {
                return '<div>' . esc_html($reason) . '</div>';
            }, (array) $reasons[$character->getGuid()]);
            echo '<div class="acore-char-blocked-row">'
                . self::charIconsHtml($character->getRace(), $character->getClass(), $character->getCharIconUrl(), $character->getClassIconUrl(), 24)
                . '<span class="acore-char-blocked-name">' . esc_html($character->getName()) . '</span>'
                . '<span class="acore-char-blocked-reason">' . implode('', $lines) . '</span>'
                . '</div>';
        }
        echo '</div></div>';
    }

    /**
     * A note on the product page and the same text in a pop-up when "Add to cart" is pressed, so the buyer clearly
     * sees what the service includes before buying. $notes: sku => HTML (already escaped). For a variable product
     * ($isVariable) the chosen variation's note is shown.
     */
    public static function serviceNotice(array $notes, $sku, bool $isVariable): void {
        if (empty($notes)) {
            return;
        }
        self::panelBackground();
        $style = 'margin: 0.75em 0; padding: 8px 12px; border-left: 4px solid #5865f2; border-radius: 4px;';
        foreach ($notes as $noteSku => $text) {
            echo '<div class="acore-service-includes" data-sku="' . esc_attr($noteSku) . '" style="' . $style . '"' . ($isVariable ? ' hidden' : '') . '>'
                . '<strong>' . esc_html__('Included:', 'acore-wp-plugin') . '</strong> ' . $text . '</div>';
        }
        ?>
        <div class="acore-includes-modal" id="acore-includes-modal" hidden role="dialog" aria-modal="true" aria-labelledby="acore-includes-modal-title"
             style="position: fixed; inset: 0; z-index: 100000; display: none; align-items: center; justify-content: center; padding: 16px; background: rgba(0, 0, 0, 0.6);">
            <div style="width: 100%; max-width: 440px; padding: 20px 22px; border-radius: 10px; border: 1px solid var(--acore-border, #dcdcde);
                        background: var(--acore-surface, #fff); color: var(--acore-text, #1d2327); box-shadow: 0 12px 40px rgba(0, 0, 0, 0.45);">
                <h3 id="acore-includes-modal-title" style="margin: 0 0 10px; font-size: 1.15em;"><?= esc_html__('Before you add it to the cart', 'acore-wp-plugin') ?></h3>
                <div class="acore-includes-modal-text" style="margin: 0 0 18px; line-height: 1.5;"></div>
                <div style="display: flex; justify-content: flex-end; gap: 8px; flex-wrap: wrap;">
                    <button type="button" class="button acore-includes-cancel"><?= esc_html__('Cancel', 'acore-wp-plugin') ?></button>
                    <button type="button" class="button alt acore-includes-confirm"><?= esc_html__('I understand, add to cart', 'acore-wp-plugin') ?></button>
                </div>
            </div>
        </div>
        <?php // no data-cfasync: this uses jQuery, which Cloudflare Rocket Loader defers as well ?>
        <script>
            (function () {
                const notes = <?= wp_json_encode($notes) ?>;
                const modal = document.getElementById("acore-includes-modal");
                const form = (modal && modal.closest("form.cart")) || document.querySelector("form.cart");
                if (!form || !modal) {
                    return;
                }
                modal.style.display = "none";
                const text = modal.querySelector(".acore-includes-modal-text");
                let sku = <?= wp_json_encode($isVariable ? '' : $sku) ?>;
                let confirmed = false;
                let submitter = null;

                function close() {
                    modal.hidden = true;
                    modal.style.display = "none";
                }
                if (window.jQuery) {
                    jQuery(form)
                        // a variation change closes the pop-up: Confirm must only add the variation it described
                        .on("found_variation", function (event, variation) {
                            close();
                            sku = variation.sku || "";
                            form.querySelectorAll(".acore-service-includes").forEach(function (note) {
                                note.hidden = note.dataset.sku !== sku;
                            });
                        })
                        .on("reset_data", function () {
                            close();
                            sku = "";
                            form.querySelectorAll(".acore-service-includes").forEach(function (note) {
                                note.hidden = true;
                            });
                        });
                }
                form.addEventListener("submit", function (event) {
                    if (confirmed || !notes[sku]) {
                        confirmed = false;
                        return;
                    }
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    submitter = event.submitter || form.querySelector(".single_add_to_cart_button");
                    text.innerHTML = notes[sku];
                    modal.hidden = false;
                    modal.style.display = "flex";
                    modal.querySelector(".acore-includes-confirm").focus();
                }, true);
                modal.querySelector(".acore-includes-cancel").addEventListener("click", close);
                modal.addEventListener("click", function (event) {
                    if (event.target === modal) close();
                });
                document.addEventListener("keydown", function (event) {
                    if (event.key === "Escape" && !modal.hidden) close();
                });
                modal.querySelector(".acore-includes-confirm").addEventListener("click", function () {
                    close();
                    confirmed = true;
                    if (form.requestSubmit) {
                        form.requestSubmit(submitter && submitter.form === form ? submitter : undefined);
                    } else if (submitter) {
                        submitter.click();
                    } else {
                        form.submit();
                    }
                });
            })();
        </script>
        <?php
    }

    /**
     * Loads web/assets/icon-select, which shows the icons of selects with a data-icon-select
     * attribute. Scripts go in the footer, so they run before the 3D viewer's module.
     */
    public static function enqueueIconSelect(): void {
        foreach (['style' => 'icon-select.css', 'script' => 'icon-select.js'] as $type => $file) {
            $path = 'web/assets/icon-select/' . $file;
            $version = @filemtime(ACORE_PATH_PLG . $path) ?: null;
            if ($type === 'style') {
                wp_enqueue_style('acore-icon-select', ACORE_URL_PLG . $path, [], $version);
            } else {
                wp_enqueue_script('acore-icon-select', ACORE_URL_PLG . $path, [], $version, true);
            }
        }
    }

    public static function loginPrompt(): void {
        echo '<br><br><span style="color: #ff7961;">Please <a href="/wp-login.php">log-in</a> or <a href="/wp-login.php?action=register">register</a> an account.</span><br>';
    }

    public static function destCharacter($label): void {
        ?>
        <div class="acore-gift-field">
            <label for="acore_char_dest"><?= $label ?></label>
            <input type="text" placeholder="Character name..." id="acore_char_dest" class="acore_char_dest" name="acore_char_dest">
            <br>
        </div>
        <?php
    }

    public static function destAccount(): void {
        ?>
        <label for="acore_dest_account">Destination account: </label>
        <input required type="text" id="acore_dest_account" class="acore_dest_account" name="acore_dest_account">
        <br>
        <?php
    }

    /**
     * @param int    $id   item id, itemset id, or 0 for products that only force an NPC display id
     * @param string $kind 'item' or 'itemset'
     */
    public static function get3dViewer(int $id = 0, string $kind = 'item'): void {
        ModelViewer::render($id, $kind);
    }

}
