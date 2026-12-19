<?php

namespace ACore\Hooks\WooCommerce;

use ACore\Manager\ACoreServices;

/**
 * 3D model viewer shown on shop product pages.
 *
 * The page gets one JSON config (product, the user's characters with their visible gear) and
 * web/assets/model-viewer/model-viewer.js renders it with the Wowhead/ZamImg viewer.
 * Character rendering and mounted characters take inspiration from
 * https://github.com/r-o-b-o-t-o/azerothcore-armory (MIT).
 */
class ModelViewer {

    const PLAYABLE_RACES = [1, 2, 3, 4, 5, 6, 7, 8, 10, 11];

    // character_inventory slots that show on the model: head, shoulders, shirt, chest, waist, legs,
    // feet, wrists, hands, back, main hand, off hand, ranged, tabard
    const VISIBLE_EQUIPMENT_SLOTS = [0, 2, 3, 4, 5, 6, 7, 8, 9, 14, 15, 16, 17, 18];

    const ITEM_CLASS_MISC = 15;
    const ITEM_SUBCLASS_PET = 2;
    const ITEM_SUBCLASS_MOUNT = 5;

    const ITEM_FLAG2_FACTION_HORDE = 0x1;
    const ITEM_FLAG2_FACTION_ALLIANCE = 0x2;
    const RACE_MASK_HORDE = 690;      // orc, undead, tauren, troll, blood elf
    const RACE_MASK_ALLIANCE = 1101;  // human, dwarf, night elf, gnome, draenei

    /** True once a viewer driven by the character select was printed on this page. */
    private static $characterPreview = false;

    public static function usesCharacterSelect(): bool {
        return self::$characterPreview;
    }

    public static function baseUrl(): string {
        return trailingslashit(apply_filters('acore_3d_viewer_base_url', 'https://wowgaming.altervista.org/modelviewer/'));
    }

    /**
     * @param int    $id   item id, itemset id, or 0 when only a forced NPC display id is set
     * @param string $kind 'item' or 'itemset'
     */
    public static function render(int $id = 0, string $kind = 'item'): void {
        global $post;
        if (!$post || get_post_meta($post->ID, '_custom_3d_checkbox', true) !== 'yes') {
            return;
        }

        $npcDisplayId = absint(get_post_meta($post->ID, '_3d_npc_displayid', true));
        $itemDisplayId = absint(get_post_meta($post->ID, '_3d_item_displayid', true));

        if ($id === 0 && $npcDisplayId === 0) {
            return;
        }

        $product = [
            'kind' => $kind,
            'itemIds' => [],
            'itemDisplayId' => $itemDisplayId,
            'npcDisplayId' => $npcDisplayId,
            'isMount' => false,
            'isPet' => false,
        ];

        if ($id !== 0) {
            try {
                if ($kind === 'itemset') {
                    $items = self::getItemsetItems($id);
                    $product['itemIds'] = array_keys($items);
                    $product['raceMasks'] = (object) $items;
                } else {
                    $product['itemIds'] = [$id];
                    $class = self::getItemClass($id);
                    if ($class && $class['class'] === self::ITEM_CLASS_MISC) {
                        $product['isMount'] = $class['subclass'] === self::ITEM_SUBCLASS_MOUNT;
                        $product['isPet'] = $class['subclass'] === self::ITEM_SUBCLASS_PET;
                    }
                }
            } catch (\Throwable $e) {
                error_log('[acore] 3D viewer: world DB lookup failed: ' . $e->getMessage());
            }
        }

        $isNpcOnly = $id === 0 || $product['isPet'];
        $characters = [];
        if (!$isNpcOnly && is_user_logged_in()) {
            try {
                $characters = self::getCharacters();
            } catch (\Throwable $e) {
                error_log('[acore] 3D viewer: characters lookup failed: ' . $e->getMessage());
            }
            self::$characterPreview = true;
        }

        $config = [
            'viewerScript' => self::baseUrl() . 'scripts/viewer.min.js',
            'contentPath' => self::baseUrl() . 'data/get.php?path=',
            'displayIdApi' => self::baseUrl() . 'data/get-displayid.php',
            'product' => $product,
            'defaults' => self::getDefaultRaceGender($post->ID),
            'races' => self::PLAYABLE_RACES,
            'characters' => $characters,
            'i18n' => [
                'race' => __('Race', 'acore-wp-plugin'),
                'gender' => __('Gender', 'acore-wp-plugin'),
                'male' => __('Male', 'acore-wp-plugin'),
                'female' => __('Female', 'acore-wp-plugin'),
                'hideHelmet' => __('Hide helmet', 'acore-wp-plugin'),
                'hideCloak' => __('Hide cloak', 'acore-wp-plugin'),
                'hideTabard' => __('Hide tabard', 'acore-wp-plugin'),
                'loading' => __('Loading 3D model...', 'acore-wp-plugin'),
                'unavailable' => __('3D preview not available for this product.', 'acore-wp-plugin'),
                'previewOnly' => __('Preview only: select one of your characters to buy it.', 'acore-wp-plugin'),
                'raceNames' => [
                    1 => __('Human', 'acore-wp-plugin'), 2 => __('Orc', 'acore-wp-plugin'),
                    3 => __('Dwarf', 'acore-wp-plugin'), 4 => __('Night Elf', 'acore-wp-plugin'),
                    5 => __('Undead', 'acore-wp-plugin'), 6 => __('Tauren', 'acore-wp-plugin'),
                    7 => __('Gnome', 'acore-wp-plugin'), 8 => __('Troll', 'acore-wp-plugin'),
                    10 => __('Blood Elf', 'acore-wp-plugin'), 11 => __('Draenei', 'acore-wp-plugin'),
                ],
            ],
        ];

        FieldElements::enqueueIconSelect();
        $json = wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        ?>
        <script type="application/json" id="acore-3d-viewer-config"><?= $json ?></script>
        <link rel="stylesheet" href="<?= esc_url(self::assetUrl('model-viewer.css')) ?>">
        <script type="module" src="<?= esc_url(self::assetUrl('model-viewer.js')) ?>"></script>
        <?php
    }

    /** URL of a viewer asset, versioned by its modification time so browsers fetch it again after an update. */
    private static function assetUrl(string $file): string {
        $path = 'web/assets/model-viewer/' . $file;
        $version = @filemtime(ACORE_PATH_PLG . $path);
        return ACORE_URL_PLG . $path . ($version ? '?ver=' . $version : '');
    }

    /**
     * Product race/gender settings, used when no character is selected.
     * Race 0 and gender 2 mean random.
     */
    private static function getDefaultRaceGender(int $postId): array {
        $race = get_post_meta($postId, '_3d_race', true);
        $gender = get_post_meta($postId, '_3d_gender', true);

        $race = $race === '' ? 1 : intval($race);
        if (!in_array($race, self::PLAYABLE_RACES, true)) {
            $race = self::PLAYABLE_RACES[array_rand(self::PLAYABLE_RACES)];
        }

        $gender = $gender === '' ? 0 : intval($gender);
        if ($gender !== 0 && $gender !== 1) {
            $gender = rand(0, 1);
        }

        return ['race' => $race, 'gender' => $gender];
    }

    private static function getItemClass(int $itemId): ?array {
        $conn = ACoreServices::I()->getWorldEm()->getConnection();
        $row = $conn->executeQuery(
            "SELECT `class`, `subclass` FROM `item_template` WHERE `entry` = ?",
            [$itemId]
        )->fetchAssociative();

        return $row ? ['class' => intval($row['class']), 'subclass' => intval($row['subclass'])] : null;
    }

    /**
     * The items of a set mapped to the races that can use them (-1: any race), so the preview can
     * pick the Alliance or Horde version of a piece for the character's race. Faction pieces are
     * marked by AllowableRace or by the faction flags in FlagsExtra.
     */
    private static function getItemsetItems(int $itemsetId): array {
        $conn = ACoreServices::I()->getWorldEm()->getConnection();
        $rows = $conn->executeQuery(
            "SELECT `entry`, `AllowableRace`, `FlagsExtra` FROM `item_template` WHERE `itemset` = ? ORDER BY `InventoryType`, `entry`",
            [$itemsetId]
        )->fetchAllAssociative();

        $items = [];
        foreach ($rows as $row) {
            $races = intval($row['AllowableRace']) > 0 ? intval($row['AllowableRace']) : -1;
            $flags = intval($row['FlagsExtra']);
            $horde = ($flags & self::ITEM_FLAG2_FACTION_HORDE) !== 0;
            $alliance = ($flags & self::ITEM_FLAG2_FACTION_ALLIANCE) !== 0;
            if ($horde !== $alliance) {
                $races &= $horde ? self::RACE_MASK_HORDE : self::RACE_MASK_ALLIANCE;
            }
            $items[intval($row['entry'])] = $races;
        }
        return $items;
    }

    /**
     * The current user's characters that are neither deleted nor banned, in the order the user
     * saved on the Characters page, each with its visible gear (transmog applied).
     */
    private static function getCharacters(): array {
        $accId = intval(ACoreServices::I()->getAcoreAccountId());
        if ($accId <= 0) {
            return [];
        }

        $conn = ACoreServices::I()->getCharacterEm()->getConnection();
        $rows = $conn->executeQuery(
            "SELECT c.`guid`, c.`name`, c.`race`, c.`gender`, c.`class`,
                    c.`skin`, c.`face`, c.`hairStyle`, c.`hairColor`, c.`facialStyle`
             FROM `characters` c
             WHERE c.`account` = ? AND c.`deleteDate` IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM `character_banned` cb
                   WHERE cb.`guid` = c.`guid` AND cb.`active` = 1
                     AND (cb.`unbandate` = 0 OR cb.`unbandate` = cb.`bandate` OR cb.`unbandate` > UNIX_TIMESTAMP())
               )
             ORDER BY (c.`order` IS NULL), c.`order`, c.`guid`",
            [$accId]
        )->fetchAllAssociative();

        if (!$rows) {
            return [];
        }

        $guids = array_map(function ($row) { return intval($row['guid']); }, $rows);
        $gear = self::getVisibleGear($conn, $guids);

        $characters = [];
        foreach ($rows as $row) {
            $guid = intval($row['guid']);
            $characters[] = [
                'guid' => $guid,
                'name' => $row['name'],
                'race' => intval($row['race']),
                'gender' => intval($row['gender']),
                'class' => intval($row['class']),
                'skin' => intval($row['skin']),
                'face' => intval($row['face']),
                'hairStyle' => intval($row['hairStyle']),
                'hairColor' => intval($row['hairColor']),
                'facialStyle' => intval($row['facialStyle']),
                'gear' => $gear[$guid] ?? [],
            ];
        }
        return $characters;
    }

    /**
     * @return array guid => list of ['slot' => equipment slot, 'entry' => item id to show]
     */
    private static function getVisibleGear($conn, array $guids): array {
        $guidList = implode(',', array_map('intval', $guids));
        $slotList = implode(',', self::VISIBLE_EQUIPMENT_SLOTS);

        $base = "SELECT ci.`guid`, ci.`slot`, ii.`itemEntry`%s
                 FROM `character_inventory` ci
                 JOIN `item_instance` ii ON ii.`guid` = ci.`item`
                 %s
                 WHERE ci.`bag` = 0 AND ci.`slot` IN ($slotList) AND ci.`guid` IN ($guidList)";

        // mod-transmog keeps the shown item in custom_transmogrification; without the module the table is missing.
        try {
            $rows = $conn->executeQuery(sprintf(
                $base,
                ", ct.`FakeEntry`",
                "LEFT JOIN `custom_transmogrification` ct ON ct.`GUID` = ci.`item`"
            ))->fetchAllAssociative();
        } catch (\Throwable $e) {
            $rows = $conn->executeQuery(sprintf($base, "", ""))->fetchAllAssociative();
        }

        $gear = [];
        foreach ($rows as $row) {
            $fake = isset($row['FakeEntry']) ? intval($row['FakeEntry']) : 0;
            // mod-transmog uses FakeEntry 1 for a hidden piece
            if ($fake === 1) {
                continue;
            }
            $gear[intval($row['guid'])][] = [
                'slot' => intval($row['slot']),
                'entry' => $fake > 0 ? $fake : intval($row['itemEntry']),
            ];
        }
        return $gear;
    }
}
