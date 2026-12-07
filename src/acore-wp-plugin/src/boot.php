<?php

define('FS_METHOD', 'direct');

require_once ACORE_PATH_PLG . 'src/Utils/AcoreUtils.php';
require_once ACORE_PATH_PLG . 'src/Utils/AcoreCharColors.php';

require_once ACORE_PATH_PLG . 'src/Deps/class-tgm-plugin-activation.php';

require_once ACORE_PATH_PLG . 'src/Components/AdminPanel/AdminPanel.php';
require_once ACORE_PATH_PLG . 'src/Components/AdminPanel/LogCleanup.php';
require_once ACORE_PATH_PLG . 'src/Components/CharactersMenu/CharactersMenu.php';
require_once ACORE_PATH_PLG . 'src/Components/CharactersMenu/CharacterDumpWriter.php';
require_once ACORE_PATH_PLG . 'src/Components/CharactersMenu/CharacterDumpApi.php';
require_once ACORE_PATH_PLG . 'src/Components/UnstuckMenu/UnstuckMenu.php';
require_once ACORE_PATH_PLG . 'src/Components/MailReturnMenu/MailReturnMenu.php';
require_once ACORE_PATH_PLG . 'src/Components/ResurrectionScrollMenu/ResurrectionScrollMenu.php';
require_once ACORE_PATH_PLG . 'src/Components/ServerInfo/ServerInfo.php';
require_once ACORE_PATH_PLG . 'src/Components/Tools/ToolsInfo.php';
require_once ACORE_PATH_PLG . 'src/Components/UserPanel/UserMenu.php';

require_once ACORE_PATH_PLG . 'src/Hooks/Subscriptions/sync_subscription.php';

require_once ACORE_PATH_PLG . 'src/Hooks/Various/tgmplugin_activator.php';
require_once ACORE_PATH_PLG . 'src/Hooks/Various/DarkMode.php';

require_once ACORE_PATH_PLG . 'src/Hooks/User/Include.php';

require_once ACORE_PATH_PLG . 'src/Hooks/WooCommerce/WooCommerce.php';
require_once ACORE_PATH_PLG . 'src/Hooks/WooCommerce/Products.php';

require_once ACORE_PATH_PLG . 'src/Manager/Tables.php';


function activate_acore_wp_plugin()
{
    ACore\Manager\create_acore_soap_logs_table();
    do_action('activate_acore_wp_plugin');
}
