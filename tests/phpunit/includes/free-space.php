<?php
/**
 * PHP's disk_free_space() as the plugin's namespace sees it: the real answer, and a note of the folder asked about
 * (Anchors_TestCase::$free_space_asked), so a test can tell where Leave safely looks for room.
 *
 * @package Windrose\Anchors
 */

namespace Windrose\Anchors;

/**
 * Free space in a folder.
 *
 * @param string $directory Folder.
 * @return float|false
 */
function disk_free_space( string $directory ) {
	\Anchors_TestCase::$free_space_asked[] = $directory;
	return \disk_free_space( $directory );
}
