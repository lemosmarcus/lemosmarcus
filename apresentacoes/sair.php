<?php
require __DIR__ . '/lib.php';
iniciar_sessao();
unset($_SESSION['cliente'], $_SESSION['pendente']);
session_regenerate_id(true);
ir('?saiu=1');
