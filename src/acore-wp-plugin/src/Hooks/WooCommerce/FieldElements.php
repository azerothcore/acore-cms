<?php

namespace ACore\Hooks\WooCommerce;

use ACore\Manager\ACoreServices;

class FieldElements {

    public static function charList($username, $deleted = false): void {
        $ACoreSrv = ACoreServices::I();
        $accRepo = $ACoreSrv->getAccountRepo();
        $charRepo = $ACoreSrv->getCharactersRepo();

        $account = $accRepo->findOneByUsername($username);
        if (!$account) {
          // if the account does not exist in the core database
          self::loginPrompt();
          return;
        }

        $accountId = $account->getId();
        $characters = $charRepo->findByAccount($accountId);
        $deletedCharacters = $charRepo->findByDeleteInfos_Account($accountId);
        $charBanRepo = $ACoreSrv->getCharactersBannedRepo();
        $accBanRepo = $ACoreSrv->getAccountBannedRepo();

        if ($accBanRepo->isActiveById($accountId)) {
            echo '<br><br><span style="color: #ff7961;">Your account is banned!</span><br>';
            return;
        }

        if ($deleted && count($deletedCharacters) == 0) {
            echo '<br><span style="color: red;">You have no deleted characters to restore.</span><br><br><br>';
            return;
        }

        if (!$deleted && (!$characters || count($characters) == 0)) {
            echo '<br><span style="color: red;">You have to create a character in-game to use this service</span><br><br><br>';
            return;
        }

        $bannedChars = array();
        ?>
        <br>
        <br>
        <label for="acore_char_sel">Select the character: </label>
        <br>
        <?php self::enqueueIconSelect(); ?>
        <select id="acore_char_sel" class="acore_char_sel" name="acore_char_sel" data-icon-select>
            <?php

            if (!$deleted) {
                foreach ($characters as $key => $value):
                    if ($charBanRepo->isActiveByGuid($value->getGuid())) {
                        $bannedChars[] = $value->getName();
                        continue;
                    }
                    echo '<option value="' . $value->getGuid() . '" data-icons="' . self::charIcons($value) . '">' . $value->getName() . '</option>';
                endforeach;
                // Lets the 3D viewer show the product alone; adding to the cart refuses guid 0, so buying still needs a character.
                if (ModelViewer::usesCharacterSelect()) {
                    echo '<option value="0" data-preview-only="1">' . esc_html__('No character (preview only)', 'acore-wp-plugin') . '</option>';
                }
            } else {
                foreach ($deletedCharacters as $key => $value):
                    $deletedLabel = $value->getDeletedName() . ' (' . $value->getLevel() . ')';
                    $deletedDate = $value->getDeleteDateFormatted();
                    if ($deletedDate !== '') {
                        $deletedLabel .= ' (' . $deletedDate . ')';
                    }
                    echo '<option value="' . $value->getGuid() . '" data-icons="' . self::charIcons($value) . '">' . $deletedLabel . '</option>';
                endforeach;
            }

            ?>
        </select>
        <br>
        <br>
        <?php
        if ($bannedChars) {
            echo "Some characters in your account are banned: <br>";
            echo implode(",", $bannedChars) . "<br>";
        }
    }

    /** Race and class icons of a character, for the data-icons attribute of its option. */
    private static function charIcons($character): string {
        return esc_attr($character->getCharIconUrl() . ' ' . $character->getClassIconUrl());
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
