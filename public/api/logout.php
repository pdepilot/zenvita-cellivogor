<?php
require __DIR__ . '/bootstrap.php';
destroy_authenticated_session();
json_out(['ok' => true]);
