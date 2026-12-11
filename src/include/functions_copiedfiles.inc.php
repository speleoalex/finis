<?php

/**
 * Files of FINIS copied into the site (css, javascripts, images, templates).
 *
 * FINIS publishes its files by copying them into the application folder
 * (FN_FinisPathToApplicationPath(), FNCC_UI_PublishAsset()) and from then on
 * the copy is used. A copy that is never refreshed hides every later change
 * of FINIS, and a copy changed by hand must not be overwritten: the register
 * {datadir}/finis_copied_files.php keeps, for every copy, the hash of the FINIS
 * file it was made from, which tells the two cases apart.
 *
 * @package Finis
 * @license http://opensource.org/licenses/gpl-license.php GNU General Public License
 */
defined('_FNEXEC') or die('Restricted access');

/**
 * Folders of FINIS whose files are copied into the site. sections/ and the
 * data folder are contents of the site, never refreshed from FINIS.
 *
 * @return array paths relative to src_finis
 */
function FN_CopiedFilesFolders()
{
    return array("controlcenter", "images", "include/javascripts", "modules", "themes");
}

/**
 * The register in memory, shared by every function of this file.
 *
 * @return array|null null until the register is read
 */
function &FN_CopiedFilesCache()
{
    static $cache = null;
    return $cache;
}

/**
 * @global array $_FN
 * @return string path of the register
 */
function FN_CopiedFilesRegisterPath()
{
    global $_FN;
    return "{$_FN['datadir']}/finis_copied_files.php";
}

/**
 * Read the register. The first time, when the file does not exist yet, the
 * copies equal to their FINIS file are registered: from then on a change of
 * FINIS refreshes them. The others were made by an older FINIS or edited, and
 * nothing says which: they stay "unknown" until an administrator decides.
 *
 * @return array path relative to both roots => array("source" => sha1 of the
 *               FINIS file the copy was made from, null when unknown,
 *               "seen" => "mtime of FINIS file:mtime of copy" last examined)
 */
function FN_CopiedFilesRegister()
{
    $cache = &FN_CopiedFilesCache();
    if ($cache !== null)
    {
        return $cache;
    }
    $file = FN_CopiedFilesRegisterPath();
    if (!file_exists($file))
    {
        $entries = array();
        foreach (FN_CopiedFilesFind() as $relPath => $paths)
        {
            $hash = sha1_file($paths['source']);
            if ($hash === sha1_file($paths['copy']))
            {
                $entries[$relPath] = array("source" => $hash);
            }
        }
        // Written even when empty: the scan must not run again at each request.
        if (FN_CopiedFilesSet($entries))
        {
            return $cache;
        }
        $cache = $entries;
        return $cache;
    }
    $cache = FN_CopiedFilesDecode(file_get_contents($file));
    return $cache;
}

/**
 * @param string|false $contents of the register file
 * @return array
 */
function FN_CopiedFilesDecode($contents)
{
    $contents = (string)$contents;
    $start = strpos($contents, "\n");
    $register = ($start === false) ? null : json_decode(substr($contents, $start + 1), true);
    return is_array($register) ? $register : array();
}

/**
 * Change entries of the register, under a lock: two requests may refresh
 * different files at the same time.
 *
 * @param array $entries path => entry, or path => null to remove it
 * @return bool false when the register cannot be written
 */
function FN_CopiedFilesSet($entries)
{
    $cache = &FN_CopiedFilesCache();
    $handle = @fopen(FN_CopiedFilesRegisterPath(), "c+");
    if (!$handle)
    {
        return false;
    }
    flock($handle, LOCK_EX);
    $register = FN_CopiedFilesDecode(stream_get_contents($handle));
    foreach ($entries as $relPath => $entry)
    {
        if ($entry === null)
        {
            unset($register[$relPath]);
        }
        else
        {
            $register[$relPath] = $entry;
        }
    }
    ksort($register);
    ftruncate($handle, 0);
    rewind($handle);
    fwrite($handle, "<?php exit(0); ?>\n" . json_encode($register, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    fflush($handle);
    flock($handle, LOCK_UN);
    fclose($handle);
    $cache = $register;
    return true;
}

/**
 * The files of the site that are copies of a FINIS file: same path under
 * the site and under FINIS, in FN_CopiedFilesFolders() or in the register.
 * PHP files are left out: a site module with its own section.php replaces the
 * FINIS module, it is not a copy.
 *
 * @global array $_FN
 * @return array path => array("source" => FINIS file, "copy" => site file)
 */
function FN_CopiedFilesFind()
{
    global $_FN;
    $finis = realpath($_FN['src_finis']);
    $site = realpath($_FN['src_application']);
    if ($finis === false || $site === false || $finis === $site)
    {
        return array();
    }
    $relPaths = array();
    foreach (FN_CopiedFilesFolders() as $folder)
    {
        if (!is_dir("$finis/$folder"))
        {
            continue;
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$finis/$folder", FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file)
        {
            $relPaths[] = str_replace(DIRECTORY_SEPARATOR, "/", substr($file->getPathname(), strlen($finis) + 1));
        }
    }
    $cache = &FN_CopiedFilesCache();
    if (is_array($cache))
    {
        // Only keys inside the folders of the copies: a key written by an
        // older version may name a file of the site (languages/*/lang.csv).
        $folders = "#^(" . implode("|", array_map(function ($folder) { return preg_quote($folder, "#"); }, FN_CopiedFilesFolders())) . ")/#";
        $relPaths = array_merge($relPaths, preg_grep($folders, array_keys($cache)));
    }
    $found = array();
    foreach ($relPaths as $relPath)
    {
        // Keys of a register written before the keys were normalized ("./x",
        // "x//y") are skipped: the same file is also listed under its real key.
        if (preg_match('/\.php[0-9]?$|~$/i', $relPath) || preg_match('#(^|/)\.{1,2}/|//#', $relPath))
        {
            continue;
        }
        if (is_file("$finis/$relPath") && is_file("$site/$relPath"))
        {
            $found[$relPath] = array("source" => "$finis/$relPath", "copy" => "$site/$relPath");
        }
    }
    ksort($found);
    return $found;
}

/**
 * How a copy stands against its FINIS file.
 *
 * @param string $source FINIS file
 * @param string $copy site file
 * @param string $relPath key of the register
 * @return string current (equal), outdated (FINIS changed, the copy did not),
 *                customized (the copy changed, FINIS did not), conflict (both
 *                changed), unknown (copy not in the register and different)
 */
function FN_CopiedFileStatus($source, $copy, $relPath)
{
    $sourceHash = sha1_file($source);
    $copyHash = sha1_file($copy);
    if ($sourceHash === $copyHash)
    {
        return "current";
    }
    $register = FN_CopiedFilesRegister();
    $known = isset($register[$relPath]['source']) ? $register[$relPath]['source'] : null;
    if ($known === null)
    {
        return "unknown";
    }
    if ($copyHash === $known)
    {
        return "outdated";
    }
    return ($sourceHash === $known) ? "customized" : "conflict";
}

/**
 * Copy a FINIS file over its copy in the site and register it.
 *
 * @global array $_FN
 * @param string $source FINIS file
 * @param string $copy site file
 * @param string $relPath key of the register
 * @param bool $backup keep the replaced copy in {datadir}/_backup/copied_files/
 * @return bool
 */
function FN_CopiedFileReplace($source, $copy, $relPath, $backup)
{
    global $_FN;
    // Writing the first entry would create the register file and skip the
    // registration of the copies already in the site.
    FN_CopiedFilesRegister();
    if ($backup && is_file($copy))
    {
        if (!FN_Copy($copy, "{$_FN['datadir']}/_backup/copied_files/$relPath." . date("YmdHis"), true))
        {
            return false;
        }
    }
    if (!FN_Copy($source, $copy, true))
    {
        return false;
    }
    // Without this the next filemtime() would still give the date of the file
    // just replaced.
    clearstatcache(true, $copy);
    FN_CopiedFilesSet(array($relPath => array("source" => sha1_file($source))));
    return true;
}

/**
 * Copy a FINIS file into the site when the copy is missing, refresh it when
 * FINIS changed it and the copy was not edited.
 *
 * Runs at every use of a copied file, so the usual case costs two filemtime():
 * the files are read only when the FINIS file is newer than the copy, and
 * only once for the same pair of dates (recorded in "seen").
 *
 * @param string $source FINIS file
 * @param string $copy site file
 * @param string $relPath key of the register
 * @param bool $overwriteUnknown also replace a copy not in the register (the
 *             control center assets, always refreshed until now)
 */
function FN_CopiedFilePublish($source, $copy, $relPath, $overwriteUnknown = false)
{
    if (!is_file($source))
    {
        return;
    }
    if (!file_exists($copy))
    {
        FN_CopiedFileReplace($source, $copy, $relPath, false);
        return;
    }
    $sourceTime = filemtime($source);
    $copyTime = filemtime($copy);
    if ($sourceTime <= $copyTime)
    {
        return;
    }
    $register = FN_CopiedFilesRegister();
    $seen = "$sourceTime:$copyTime";
    if (isset($register[$relPath]['seen']) && $register[$relPath]['seen'] === $seen)
    {
        return;
    }
    $status = FN_CopiedFileStatus($source, $copy, $relPath);
    if ($status === "outdated" || ($status === "unknown" && $overwriteUnknown))
    {
        FN_CopiedFileReplace($source, $copy, $relPath, $status !== "outdated");
        return;
    }
    $entry = isset($register[$relPath]) ? $register[$relPath] : array("source" => null);
    if ($status === "current")
    {
        $entry['source'] = sha1_file($source);
    }
    $entry['seen'] = $seen;
    FN_CopiedFilesSet(array($relPath => $entry));
}
