<?php
require_once __DIR__ . '/d1_client.php';

$conn = mysqli_connect();
if (!$conn) {
	die("Connection failed: " . mysqli_connect_error());
}

?>
