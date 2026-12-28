<?php

/**
 * Missing Help documents must not be read before the row is known to exist.
 *
 * misc.php?action=help&hid=999999 asks for a document the query does not
 * return. mysqli_fetch_array() is null there, and SQLite's fetch is false.
 * Reading ['section'] from either value warns on PHP 8 before the invalid
 * document message is shown.
 */

$source = file_get_contents(dirname(__DIR__).'/misc.php');
$lookup = strpos($source, "WHERE h.hid='{\$hid}'");
if($lookup === false)
{
	fwrite(STDERR, "help document lookup not found\n");
	exit(1);
}

$window = substr($source, $lookup, 400);
if(strpos($window, 'if($helpdoc && $helpdoc[\'section\'] != 0 && $helpdoc[\'enabled\'] != 0)') === false)
{
	fwrite(STDERR, "missing help document is still read before the row is checked\n");
	exit(1);
}

foreach(array(null, false) as $helpdoc)
{
	$warned = false;
	set_error_handler(function() use (&$warned) {
		$warned = true;
		return true;
	});
	$visible = $helpdoc && $helpdoc['section'] != 0 && $helpdoc['enabled'] != 0;
	restore_error_handler();

	if($warned || $visible)
	{
		fwrite(STDERR, "empty help document result was treated as a row\n");
		exit(1);
	}
}

$disabled = array('section' => 0, 'enabled' => 1);
$hidden = array('section' => 1, 'enabled' => 0);
$shown = array('section' => 1, 'enabled' => 1);
if(($disabled && $disabled['section'] != 0 && $disabled['enabled'] != 0) || ($hidden && $hidden['section'] != 0 && $hidden['enabled'] != 0))
{
	fwrite(STDERR, "disabled help document or section would still be shown\n");
	exit(1);
}
if(!($shown && $shown['section'] != 0 && $shown['enabled'] != 0))
{
	fwrite(STDERR, "enabled help document would be hidden\n");
	exit(1);
}

echo "ok\n";
