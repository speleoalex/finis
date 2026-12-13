<?php

/**
 * Update from archives, for installations without a .git (case D).
 *
 * The followed repository is downloaded as a zip at the remote commit, and each
 * of its submodules at the commit the repository records: the zips that GitHub
 * generates leave the folders of the submodules empty. github.com only.
 *
 * Only the files that differ are written. The list of the files installed and
 * their hashes ({datadir}/_update/archive_files.php) tells the files edited in
 * the site (saved in {datadir}/_backup/ before they are replaced or deleted)
 * and the files gone from the new version (deleted). The first update has no
 * list: every file that differs is saved before being replaced, none deleted.
 * Nothing is written in the data folder.
 *
 * @package Finis_controlcenter
 * @license http://opensource.org/licenses/gpl-license.php GNU General Public License
 */
defined('_FNEXEC') or die('Restricted access');

/**
 * Why the update from archives cannot be used.
 *
 * @param array $state FNUPD_State()
 * @return string "" when it can
 */
function FNUPD_ArchiveUnavailable($state)
{
    if ($state['case'] !== "D" || $state['settings'] === null || $state['settings']['error'] !== "")
    {
        return "only for installations without .git";
    }
    if (!class_exists("ZipArchive"))
    {
        return "the PHP extension zip is missing";
    }
    if (!function_exists("curl_init") && !ini_get("allow_url_fopen"))
    {
        return "PHP cannot download files: neither curl nor allow_url_fopen";
    }
    if (FNUPD_GitHubRepo($state['settings']['url']) === null)
    {
        return "the archives can be downloaded only from github.com";
    }
    return "";
}

/**
 * Download an https url into a file, without keeping it in memory.
 *
 * @param string $url
 * @param string $file
 * @return string error, "" when done
 */
function FNUPD_Download($url, $file)
{
    $handle = @fopen($file, "wb");
    if (!$handle)
    {
        return "cannot write $file";
    }
    if (function_exists("curl_init"))
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, array(CURLOPT_FILE => $handle, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 20, CURLOPT_TIMEOUT => 900, CURLOPT_USERAGENT => "FINIS"));
        $done = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        if (PHP_VERSION_ID < 80000) curl_close($curl);
        fclose($handle);
        return ($done && $status == 200) ? "" : "download failed ($status $error): $url";
    }
    $source = @fopen($url, "rb", false, stream_context_create(array("http" => array("timeout" => 900, "user_agent" => "FINIS"))));
    $copied = $source ? stream_copy_to_stream($source, $handle) : false;
    if ($source)
    {
        fclose($source);
    }
    fclose($handle);
    return ($copied === false) ? "download failed: $url" : "";
}

/**
 * Extract a zip of GitHub into $dir, without its top folder ("repo-<commit>/").
 *
 * Each name is checked before it is written (no absolute path, no "..", no
 * backslash): ZipArchive::extractTo() would write wherever the archive says.
 * Symbolic links are skipped.
 *
 * @param string $zipFile
 * @param string $dir existing folder
 * @return string error, "" when done
 */
function FNUPD_ExtractZip($zipFile, $dir)
{
    $zip = new ZipArchive();
    if ($zip->open($zipFile) !== true)
    {
        return "the archive cannot be opened";
    }
    $error = "";
    for ($i = 0; $i < $zip->numFiles && $error === ""; $i++)
    {
        $name = (string)$zip->getNameIndex($i);
        $relPath = substr($name, strpos($name, "/") + 1);
        if (strpos($name, "/") === false || $relPath === "" || substr($relPath, -1) === "/")
        {
            continue;
        }
        $parts = explode("/", $relPath);
        if (strpbrk($relPath, "\\\0:") !== false || in_array("..", $parts, true) || in_array(".", $parts, true) || in_array("", $parts, true))
        {
            $error = "invalid name in the archive: $name";
            break;
        }
        $zip->getExternalAttributesIndex($i, $system, $attributes);
        if ($system == ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) == 0120000)
        {
            continue;
        }
        $target = "$dir/$relPath";
        $source = $zip->getStream($name);
        $handle = (FN_MkDir(dirname($target)) && $source) ? @fopen($target, "wb") : false;
        if (!$handle || stream_copy_to_stream($source, $handle) === false)
        {
            $error = "cannot extract $relPath";
        }
        if ($handle)
        {
            fclose($handle);
        }
        if ($source)
        {
            fclose($source);
        }
    }
    $zip->close();
    return $error;
}

/**
 * Commit and repository of a submodule at a commit of its repository,
 * from the contents API of GitHub.
 *
 * @param array $github FNUPD_GitHubRepo() of the repository
 * @param string $path of the submodule
 * @param string $commit of the repository
 * @return array commit, github (FNUPD_GitHubRepo() of the submodule), error
 */
function FNUPD_SubmoduleCommit($github, $path, $commit)
{
    $body = FNUPD_HttpGet("https://api.github.com/repos/{$github['owner']}/{$github['repo']}/contents/" . str_replace("%2F", "/", rawurlencode($path)) . "?ref=" . rawurlencode($commit), "FINIS");
    $data = ($body === false) ? null : json_decode($body, true);
    if (!is_array($data) || !isset($data['type']) || $data['type'] !== "submodule" || !preg_match('/^[0-9a-f]{40}$/', (string)$data['sha']))
    {
        return array("commit" => "", "github" => null, "error" => "the commit of the submodule $path could not be read");
    }
    $submodule = FNUPD_GitHubRepo(preg_replace('#^git@github\.com:#', "https://github.com/", (string)$data['submodule_git_url']));
    return array("commit" => $data['sha'], "github" => $submodule, "error" => ($submodule === null) ? "the submodule $path is not on github.com" : "");
}

/**
 * Relative paths of the files under $dir.
 *
 * @param string $dir
 * @return array
 */
function FNUPD_ListFiles($dir)
{
    $files = array();
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file)
    {
        if ($file->isFile())
        {
            $files[] = str_replace("\\", "/", substr($file->getPathname(), strlen($dir) + 1));
        }
    }
    sort($files);
    return $files;
}

/**
 * The folder of the installation that the archive replaces: the one where
 * FINIS sits at the same path as in the archive ($_FN['update_path'] when set,
 * else the folder of FINIS or one of the two above it).
 *
 * @global array $_FN
 * @param array $files relative paths of the archive
 * @return string "" when the archive does not contain this FINIS
 */
function FNUPD_ArchiveRoot($files)
{
    global $_FN;
    $finis = realpath($_FN['src_finis']);
    $candidates = array();
    if (!empty($_FN['update_path']))
    {
        $candidates[] = realpath($_FN['update_path']);
    }
    else
    {
        for ($dir = dirname($finis), $level = 0; $level < 3; $dir = dirname($dir), $level++)
        {
            $candidates[] = $dir;
        }
    }
    foreach ($candidates as $dir)
    {
        $prefix = rtrim(str_replace("\\", "/", (string)$dir), "/") . "/";
        $relative = substr(str_replace("\\", "/", $finis), strlen($prefix));
        if ($dir && strpos(str_replace("\\", "/", $finis), $prefix) === 0 && in_array("$relative/FINIS.php", $files, true))
        {
            return $dir;
        }
    }
    return "";
}

/**
 * Keep a folder of the data out of the web (Apache): the backups and the
 * extracted archive hold PHP files of the site, which must not run from there.
 *
 * @param string $dir
 */
function FNUPD_DenyWeb($dir)
{
    if (!file_exists("$dir/.htaccess"))
    {
        @file_put_contents("$dir/.htaccess", "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
}

/**
 * File with the hashes of the files installed by the last update from archives.
 *
 * @global array $_FN
 * @return string
 */
function FNUPD_ArchiveListFile()
{
    global $_FN;
    return "{$_FN['datadir']}/_update/archive_files.php";
}

/**
 * Download the new version and install the files that changed.
 *
 * @global array $_FN
 * @param array $state FNUPD_State(), case D
 * @return array error, old, new, old_version, new_version, root, replaced,
 *               deleted, saved (files saved before being changed), backup
 *               (folder of the saved files), failed (files not written)
 */
function FNUPD_ArchiveUpdate($state)
{
    global $_FN;
    $settings = $state['settings'];
    $result = array("error" => "", "old" => $settings['commit'], "new" => $settings['commit'], "old_version" => $state['version'], "new_version" => "", "root" => "",
        "replaced" => 0, "deleted" => 0, "saved" => array(), "backup" => "", "failed" => array(), "submodules_error" => "");
    $result['error'] = FNUPD_ArchiveUnavailable($state);
    if ($result['error'] !== "")
    {
        return $result;
    }
    $remote = FNUPD_RemoteHead($state);
    if ($remote['error'] !== "")
    {
        $result['error'] = $remote['error'];
        return $result;
    }
    if ($remote['commit'] === $settings['commit'])
    {
        $result['error'] = "FINIS is up to date";
        return $result;
    }
    $commits = FNUPD_RemoteCommits($settings, $remote['commit']);
    if ($commits['status'] !== "ahead")
    {
        $result['error'] = ($commits['error'] !== "") ? $commits['error'] : "the installed version is not behind the remote: nothing to install";
        return $result;
    }
    @set_time_limit(0);
    ignore_user_abort(true);

    //--------------------------- download and extract ------------------------->
    $work = "{$_FN['datadir']}/_update/archive";
    FN_RemoveDir($work);
    $files = "$work/files";
    if (!FN_MkDir($files))
    {
        $result['error'] = "cannot write in {$_FN['datadir']}/_update";
        return $result;
    }
    FNUPD_DenyWeb("{$_FN['datadir']}/_update");
    $github = FNUPD_GitHubRepo($settings['url']);
    $downloads = array(array("github" => $github, "commit" => $remote['commit'], "path" => ""));
    for ($i = 0; $i < count($downloads) && $result['error'] === ""; $i++)
    {
        $item = $downloads[$i];
        $zipFile = "$work/$i.zip";
        $dir = ($item['path'] === "") ? $files : "$files/{$item['path']}";
        $result['error'] = FNUPD_Download("https://codeload.github.com/{$item['github']['owner']}/{$item['github']['repo']}/zip/{$item['commit']}", $zipFile);
        if ($result['error'] === "" && FN_MkDir($dir))
        {
            $result['error'] = FNUPD_ExtractZip($zipFile, $dir);
        }
        @unlink($zipFile);
        // submodules of the main repository only: a submodule of a submodule would need its own lookup
        if ($i === 0 && $result['error'] === "")
        {
            foreach (FNUPD_Submodules(array("worktree" => $files)) as $path)
            {
                $submodule = FNUPD_SubmoduleCommit($github, $path, $remote['commit']);
                if ($submodule['error'] !== "" || in_array("..", explode("/", $path), true))
                {
                    $result['error'] = ($submodule['error'] !== "") ? $submodule['error'] : "invalid submodule path $path";
                    break;
                }
                $downloads[] = array("github" => $submodule['github'], "commit" => $submodule['commit'], "path" => trim($path, "/"));
            }
        }
    }
    if ($result['error'] !== "")
    {
        FN_RemoveDir($work);
        return $result;
    }
    //--------------------------- download and extract -------------------------<

    //--------------------------- what changes ---------------------------------->
    $newFiles = FNUPD_ListFiles($files);
    $root = FNUPD_ArchiveRoot($newFiles);
    if ($root === "")
    {
        FN_RemoveDir($work);
        $result['error'] = "the archive does not contain this installation of FINIS: set update_path";
        return $result;
    }
    $result['root'] = $root;
    // never write in the data folder of the site
    $data = str_replace("\\", "/", (string)realpath($_FN['datadir']));
    $rootPath = str_replace("\\", "/", $root);
    $skip = ($data !== "" && strpos($data . "/", $rootPath . "/") === 0) ? substr($data, strlen($rootPath) + 1) . "/" : "";
    $listed = array();
    $listFile = FNUPD_ArchiveListFile();
    if (file_exists($listFile))
    {
        $listed = json_decode((string)substr((string)file_get_contents($listFile), strlen("<?php exit(0); ?>\n")), true);
        $listed = is_array($listed) ? $listed : array();
    }
    $hashes = array();
    $replace = array();
    $delete = array();
    $save = array();
    foreach ($newFiles as $relPath)
    {
        if ($skip !== "" && strpos($relPath, $skip) === 0)
        {
            continue;
        }
        $hashes[$relPath] = sha1_file("$files/$relPath");
        $current = is_file("$root/$relPath") ? sha1_file("$root/$relPath") : "";
        if ($current !== $hashes[$relPath])
        {
            $replace[] = $relPath;
            if ($current !== "" && (!isset($listed[$relPath]) || $listed[$relPath] !== $current))
            {
                $save[] = $relPath;
            }
        }
    }
    foreach ($listed as $relPath => $hash)
    {
        if (!isset($hashes[$relPath]) && is_file("$root/$relPath") && ($skip === "" || strpos($relPath, $skip) !== 0) && !in_array("..", explode("/", $relPath), true))
        {
            $delete[] = $relPath;
            if (sha1_file("$root/$relPath") !== $hash)
            {
                $save[] = $relPath;
            }
        }
    }
    //--------------------------- what changes ----------------------------------<

    //--------------------------- checks before writing ------------------------->
    $notWritable = array();
    foreach (array_merge($replace, $delete) as $relPath)
    {
        $path = "$root/$relPath";
        while (!file_exists($path) && dirname($path) !== $path)
        {
            $path = dirname($path);
        }
        if (!is_writable($path) || (is_file("$root/$relPath") && !is_writable(dirname("$root/$relPath"))) || is_dir("$root/$relPath"))
        {
            $notWritable[] = $relPath;
        }
    }
    if (count($notWritable) > 0)
    {
        FN_RemoveDir($work);
        $result['error'] = "PHP cannot write these files, nothing was changed:\n" . implode("\n", array_slice($notWritable, 0, 30)) . (count($notWritable) > 30 ? "\n..." : "");
        return $result;
    }
    $saveSize = 0;
    foreach ($save as $relPath)
    {
        $saveSize += filesize("$root/$relPath");
    }
    $free = @disk_free_space($_FN['datadir']);
    if ($free !== false && $free < $saveSize + 10 * 1024 * 1024)
    {
        FN_RemoveDir($work);
        $result['error'] = "not enough disk space";
        return $result;
    }
    //--------------------------- checks before writing -------------------------<

    //--------------------------- write ----------------------------------------->
    if (count($save) > 0)
    {
        $result['backup'] = "{$_FN['datadir']}/_backup/update_" . date("Ymd_His") . "_" . substr($settings['commit'], 0, 7);
        FN_MkDir($result['backup']);
        FNUPD_DenyWeb($result['backup']);
        foreach ($save as $relPath)
        {
            if (!FN_MkDir(dirname("{$result['backup']}/$relPath")) || !copy("$root/$relPath", "{$result['backup']}/$relPath"))
            {
                FN_RemoveDir($work);
                $result['error'] = "the edited files could not be saved, nothing was changed: $relPath";
                return $result;
            }
        }
        $result['saved'] = $save;
    }
    foreach ($replace as $relPath)
    {
        $target = "$root/$relPath";
        // rename() within the same filesystem replaces the file at once
        if (FN_MkDir(dirname($target)) && (@rename("$files/$relPath", $target) || @copy("$files/$relPath", $target)))
        {
            $result['replaced']++;
        }
        else
        {
            $result['failed'][] = $relPath;
        }
    }
    foreach ($delete as $relPath)
    {
        @unlink("$root/$relPath") ? $result['deleted']++ : ($result['failed'][] = $relPath);
    }
    FN_RemoveDir($work);
    @rmdir($work);
    //--------------------------- write -----------------------------------------<

    $result['new'] = $remote['commit'];
    $result['new_version'] = FNUPD_RemoteVersion($state['version'], $commits);
    file_put_contents($listFile, "<?php exit(0); ?>\n" . json_encode($hashes, JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    if (count($result['failed']) > 0)
    {
        // the installed commit stays the old one: a new update writes the missing files
        $result['error'] = "some files could not be written: update again or upload them by FTP\n" . implode("\n", array_slice($result['failed'], 0, 30));
        return $result;
    }
    file_put_contents(FNUPD_InstalledFile(), "<?php exit(0); ?>\n{$remote['commit']}" . ($result['new_version'] !== "" ? " version {$result['new_version']}" : "") . "\n");
    return $result;
}
