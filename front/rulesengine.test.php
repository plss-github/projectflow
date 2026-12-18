<?php

// Native rules test screens, reached through the plugin URL that GLPI builds for plugin rules.
// The native screen checks access too; checking here keeps the endpoint protected on its own.
Session::checkCentralAccess();

include(GLPI_ROOT . '/front/rulesengine.test.php');
