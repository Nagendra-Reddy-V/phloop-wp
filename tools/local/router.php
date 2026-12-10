<?php
// Router for PHP's built-in server: serve real files directly, send
// everything else through WordPress (what .htaccess does on Hostinger).
$root = $_SERVER['DOCUMENT_ROOT'];
$path = urldecode(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
// What Apache/LiteSpeed refuse on the real host: paths out of the site,
// dotfiles (.ht.sqlite is the local database) and logs.
if (strpos($path, '..') !== false || preg_match('#/\.|\.(log|sqlite|sql|bak)$#i', $path)) {
	http_response_code(403);
	return true;
}
if ($path !== '/' && is_file($root . $path)) {
	if (substr($path, -4) === '.php') {
		chdir(dirname($root . $path));
		require $root . $path;
		return true;
	}
	return false;
}
if (is_dir($root . $path) && is_file($root . rtrim($path, '/') . '/index.php') && strpos($path, '/wp-admin') === 0) {
	chdir($root . rtrim($path, '/'));
	require $root . rtrim($path, '/') . '/index.php';
	return true;
}
// Make WordPress see what Apache would: index.php is the script, the URL is the request.
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['SCRIPT_FILENAME'] = $root . '/index.php';
chdir($root);
require $root . '/index.php';
