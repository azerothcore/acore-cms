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
        <?php
         if (!$deleted) {
             if ($characters && count($characters) > 0) { ?>
                <img id="char-icon" style="display: inline-block;max-height: 50px;" src="<?= ACORE_URL_PLG . "web/assets/race/" . $characters[0]->getRace() . ($characters[0]->getGender() == 0 ? "m" : "f") . ".webp"; ?>" />
                <img id="class-icon" style="display: inline-block;max-height: 50px;" src="<?= ACORE_URL_PLG . "web/assets/class/" . $characters[0]->getClass() . ".webp"; ?>" />
            <?php  }
         }
         else {
            if ($deletedCharacters && count($deletedCharacters) > 0) { ?>
                <img id="char-icon" style="display: inline-block;max-height: 50px;" src="<?= ACORE_URL_PLG . "web/assets/race/" . $deletedCharacters[0]->getRace() . ($deletedCharacters[0]->getGender() == 0 ? "m" : "f") . ".webp"; ?>" />
                <img id="class-icon" style="display: inline-block;max-height: 50px;" src="<?= ACORE_URL_PLG . "web/assets/class/" . $deletedCharacters[0]->getClass() . ".webp"; ?>" />
            <?php  }
         }
        ?>
        <select id="acore_char_sel" class="acore_char_sel" name="acore_char_sel">
            <?php

            if (!$deleted) {
                foreach ($characters as $key => $value):
                    if ($charBanRepo->isActiveByGuid($value->getGuid())) {
                        $bannedChars[] = $value->getName();
                        continue;
                    }
                    echo '<option value="' . $value->getGuid() . '" data-charicon="' . $value->getCharIconUrl() . '" data-classicon="' . $value->getClassIconUrl() . '">' . $value->getName() . '</option>';
                endforeach;
            } else {
                foreach ($deletedCharacters as $key => $value):
                    $deletedLabel = $value->getDeletedName() . ' (' . $value->getLevel() . ')';
                    $deletedDate = $value->getDeleteDateFormatted();
                    if ($deletedDate !== '') {
                        $deletedLabel .= ' (' . $deletedDate . ')';
                    }
                    echo '<option value="' . $value->getGuid() . '" data-charicon="' . $value->getCharIconUrl() . '" data-classicon="' . $value->getClassIconUrl() . '">' . $deletedLabel . '</option>';
                endforeach;
            }

            ?>
        </select>
        <br>
        <br>
        <script>
            function setIcon() {
                const charicon = document.getElementById("char-icon");
                const classicon = document.getElementById("class-icon");
                const selected = document.querySelector("#acore_char_sel").selectedOptions[0];
                charicon.src = selected.dataset.charicon;
                classicon.src = selected.dataset.classicon;
                return false;
            }
            document.getElementById("acore_char_sel").onchange = setIcon;
        </script>
        <?php
        if ($bannedChars) {
            echo "Some characters in your account are banned: <br>";
            echo implode(",", $bannedChars) . "<br>";
        }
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
    public static function loginPrompt(): void {
        echo '<br><br><span style="color: #ff7961;">Please <a href="/wp-login.php">log-in</a> or <a href="/wp-login.php?action=register">register</a> an account.</span><br>';
    }


    public static function destAccount(): void {
        ?>
        <label for="acore_dest_account">Destination account: </label>
        <input required type="text" id="acore_dest_account" class="acore_dest_account" name="acore_dest_account">
        <br>
        <?php
    }

    public static function get3dViewer(int $itemId = 0): void {

        global $post;
        $is_3d_enabled = get_post_meta($post->ID, '_custom_3d_checkbox', true) === 'yes';
        $race = get_post_meta($post->ID, '_3d_race', true);
        $gender = get_post_meta($post->ID, '_3d_gender', true);
        $gender = $gender === '2' ? rand(0, 1) : $gender;
        $creatureDisplayId = get_post_meta($post->ID, '_3d_npc_displayid', true);
        $itemDisplayId = get_post_meta($post->ID, '_3d_item_displayid', true);
        $isSingleItem = get_post_meta($post->ID, '_3d_single_item', true)  === 'yes';

        if ($itemId === 0 && $creatureDisplayId === '') {
            return;
        }

        if (!$is_3d_enabled) {
            return;
        }

        ?>
        <script>$ = jQuery;</script>
        <script src="https://wowgaming.altervista.org/modelviewer/scripts/viewer.min.js"></script>
        <script type="module">
            import { generateModels } from "<?= ACORE_URL_PLG . "web/libraries/wow-model-viewer/index.js" ?>";

            function show3dModel(displayId, entity, inventoryType=0, race=1, gender=0) {
                let model;
                if (entity === 'item') {
                    <?php if ($isSingleItem) { ?>

                    const HEAD_INVENTORY_TYPE = 1;
                    const SHOULDER_INVENTORY_TYPE = 3;
                    const WEAPONS_INVENTORY_TYPE =[13,14,15,17,21,22,23,25,26];
                    let type;

                    if (WEAPONS_INVENTORY_TYPE.includes(inventoryType)) {
                        type = 1; // WEAPON
                    } else if (inventoryType === HEAD_INVENTORY_TYPE) {
                        type = 2; // HEAD
                    } else if (inventoryType === SHOULDER_INVENTORY_TYPE) {
                        type = 4; // SHOULDER
                    }
                
                    model = {
                        type,
                        id: displayId,
                    };
                    <?php } else { ?>
                        const character = {
                            race,
                            gender,
                            skin: 0,
                            face: 0,
                            hairStyle: 0,
                            hairColor: 0,
                            facialStyle: 0,
                            items: [
                                [inventoryType,  displayId],
                            ],
                        };
                        model = character;
                    <?php } ?>

                }
                else if (entity === 'npc') {
                    model = {
                        type: 8,
                        id: displayId,
                    };
                }

                const wow3dviewerId = 'acore-3d-viewer-<?= $itemId ?>';
                const productElementCSSclass = '.woocommerce-product-gallery';
                document.querySelector(productElementCSSclass).innerHTML = '';
                document.querySelector(productElementCSSclass).style.backgroundColor='black';
                document.querySelector(productElementCSSclass).id = wow3dviewerId;
                generateModels(1, `#${wow3dviewerId}`, model);
            }

            <?php if ($creatureDisplayId !== '') { ?>
            show3dModel(<?= $creatureDisplayId ?>, 'npc');
            <?php } else { ?>
            fetch('https://wowgaming.altervista.org/modelviewer/data/get-displayid.php?type=item&id=<?= $itemId ?>')
                .then(response => response.text())
                .then(data => {
                    let [displayId, entity, inventoryType] = data.split(',');

                    <?php if ($itemDisplayId !== '') { ?>
                        displayId = <?= $itemDisplayId ?>;
                    <?php } ?>

                    inventoryType = Number(inventoryType);
                    <?php if ($race !== '' && $gender !== '') { ?>
                        show3dModel(displayId, entity, inventoryType, <?= $race ?>, <?= $gender ?>);
                    <?php } else { ?>
                        show3dModel(displayId, entity, inventoryType);
                    <?php } ?>
                });
            <?php } ?>
        </script>

        <?php
    }

}
