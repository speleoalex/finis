<?php

/**
 * Updates of FINIS through git, for the page utilities/update.
 *
 * The repository updated is the one that holds the site: when FINIS is a
 * submodule (openkis), the repository that contains it, whose commits fix the
 * version of FINIS it was tested with. $_FN['update_path'], $_FN['update_remote']
 * (name of a remote or https/ssh url) and $_FN['update_branch'] change it, only
 * from config.vars.local.php: a url chosen from the web would run code chosen
 * from the web.
 *
 * Cases:
 *   A git runs and PHP can write the checkout: check and update from the page
 *   B git runs, the checkout belongs to another user: state and commands
 *   C a .git but no git for PHP (proc_open disabled, no binary): .git read
 *     in PHP, available version through the smart HTTP protocol, commands
 *   D no .git (files uploaded by FTP): the deploy records the commit it
 *     installed in {datadir}/_update/installed_commit.php; with an https
 *     update_remote and update_branch the page compares it with the remote
 *
 * The update is only a fast forward: no stash, reset or merge. Local changes
 * that touch incoming files make git refuse, and its message is shown.
 *
 * Version number (FNUPD_Version()): date of the commit and number of commits,
 * e.g. 2026.12.11.236. It grows with every update, so the page can say from
 * which version to which, and it needs no tags.
 *
 * @package Finis_controlcenter
 * @license http://opensource.org/licenses/gpl-license.php GNU General Public License
 */
defined('_FNEXEC') or die('Restricted access');

/**
 * Extra environment of the git commands (GIT_CONFIG_GLOBAL when the checkout
 * belongs to another user).
 *
 * @param array|null $values to set
 * @return array
 */
function FNUPD_GitEnvironment($values = null)
{
    static $environment = array();
    if (is_array($values))
    {
        $environment = $values;
    }
    return $environment;
}

/**
 * Run git with fixed arguments.
 *
 * @param array $args arguments, each escaped: nothing from the request
 * @param string $cwd folder where git runs
 * @param int $timeout seconds
 * @return array code (-1 when it could not run or timed out), output, error
 */
function FNUPD_Git($args, $cwd, $timeout = 120)
{
    $command = "git";
    foreach ($args as $arg)
    {
        $command .= " " . escapeshellarg($arg);
    }
    // PHP-FPM usually starts with an empty environment (clear_env)
    $env = getenv();
    if (!is_array($env))
    {
        $env = array();
    }
    if (empty($env['PATH']))
    {
        $env['PATH'] = "/usr/local/bin:/usr/bin:/bin";
    }
    if (empty($env['HOME']) && function_exists("posix_getpwuid") && function_exists("posix_geteuid"))
    {
        $user = posix_getpwuid(posix_geteuid());
        if (!empty($user['dir']))
        {
            $env['HOME'] = $user['dir'];
        }
    }
    // Bundles like XAMPP/LAMPP point it to their own libraries: the git of
    // the system then loads a libcurl of another version and fails on https.
    unset($env['LD_LIBRARY_PATH']);
    $env['GIT_TERMINAL_PROMPT'] = "0";
    $env['GIT_SSH_COMMAND'] = "ssh -o BatchMode=yes";
    $env['LC_ALL'] = "C";
    $env = array_merge($env, FNUPD_GitEnvironment());
    $pipes = array();
    $process = @proc_open($command, array(0 => array("pipe", "r"), 1 => array("pipe", "w"), 2 => array("pipe", "w")), $pipes, $cwd, $env);
    if (!is_resource($process))
    {
        return array("code" => -1, "output" => "", "error" => "git could not be started");
    }
    fclose($pipes[0]);
    $output = "";
    $error = "";
    if (strtoupper(substr(PHP_OS, 0, 3)) === "WIN")
    {
        // stream_select() does not work on the pipes of a process on Windows
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
    }
    else
    {
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $end = time() + $timeout;
        $open = array(1 => $pipes[1], 2 => $pipes[2]);
        while (count($open) > 0)
        {
            if (time() > $end)
            {
                proc_terminate($process);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($process);
                return array("code" => -1, "output" => $output, "error" => $error . "\ntimeout");
            }
            $read = array_values($open);
            $write = null;
            $except = null;
            if (@stream_select($read, $write, $except, 1) === false)
            {
                break;
            }
            foreach ($open as $index => $pipe)
            {
                $chunk = fread($pipe, 65536);
                if ($index == 1)
                {
                    $output .= (string)$chunk;
                }
                else
                {
                    $error .= (string)$chunk;
                }
                if (feof($pipe))
                {
                    unset($open[$index]);
                }
            }
        }
    }
    fclose($pipes[1]);
    fclose($pipes[2]);
    // rtrim only: the first line of git status starts with a meaningful space
    return array("code" => proc_close($process), "output" => rtrim($output), "error" => trim($error));
}

/**
 * The repository whose worktree is $worktree, read from its .git entry.
 *
 * @param string $worktree
 * @return array|null worktree, gitdir, commondir (refs and objects),
 *                    submodule (the .git is a file pointing into the modules
 *                    of another repository)
 */
function FNUPD_Repository($worktree)
{
    $git = "$worktree/.git";
    if (is_dir($git))
    {
        $gitdir = realpath($git);
    }
    elseif (is_file($git) && preg_match('/^gitdir:\s*(.+)$/m', (string)file_get_contents($git), $match))
    {
        $path = trim($match[1]);
        $gitdir = realpath(preg_match('#^([A-Za-z]:)?[/\\\\]#', $path) ? $path : "$worktree/$path");
    }
    else
    {
        return null;
    }
    if ($gitdir === false || !is_dir($gitdir))
    {
        return null;
    }
    $commondir = $gitdir;
    if (is_file("$gitdir/commondir"))
    {
        $common = realpath("$gitdir/" . trim(file_get_contents("$gitdir/commondir")));
        $commondir = ($common !== false) ? $common : $gitdir;
    }
    return array(
        "worktree" => $worktree,
        "gitdir" => $gitdir,
        "commondir" => $commondir,
        "submodule" => is_file($git) && strpos(str_replace("\\", "/", $gitdir), "/modules/") !== false,
    );
}

/**
 * The first repository found going up from $dir.
 *
 * @param string $dir
 * @return array|null see FNUPD_Repository()
 */
function FNUPD_FindRepository($dir)
{
    $dir = realpath($dir);
    while ($dir !== false && $dir !== "")
    {
        if (file_exists("$dir/.git"))
        {
            return FNUPD_Repository($dir);
        }
        $parent = dirname($dir);
        if ($parent === $dir)
        {
            break;
        }
        $dir = $parent;
    }
    return null;
}

/**
 * The repository to update: $_FN['update_path'], or the repository of FINIS,
 * or the one that contains it when FINIS is a submodule.
 *
 * @global array $_FN
 * @return array|null
 */
function FNUPD_Target()
{
    global $_FN;
    if (!empty($_FN['update_path']))
    {
        $path = realpath($_FN['update_path']);
        return ($path === false) ? null : FNUPD_Repository($path);
    }
    $repository = FNUPD_FindRepository($_FN['src_finis']);
    if ($repository !== null && $repository['submodule'])
    {
        $container = FNUPD_FindRepository(dirname($repository['worktree']));
        if ($container !== null)
        {
            return $container;
        }
    }
    return $repository;
}

/**
 * File where a deploy without git (case D) records the commit it installed.
 * A PHP file, so the web server does not show its content.
 *
 * @global array $_FN
 * @return string
 */
function FNUPD_InstalledFile()
{
    global $_FN;
    return "{$_FN['datadir']}/_update/installed_commit.php";
}

/**
 * Commit recorded by the last deploy without git.
 *
 * @return string "" when not recorded
 */
function FNUPD_InstalledCommit()
{
    $contents = (string)@file_get_contents(FNUPD_InstalledFile());
    return preg_match('/\b([0-9a-f]{40}|[0-9a-f]{64})\b/', $contents, $match) ? $match[1] : "";
}

/**
 * Version number recorded by the last deploy without git ("version
 * 2026.12.11.236" next to the commit).
 *
 * @return string "" when not recorded
 */
function FNUPD_InstalledVersion()
{
    $contents = (string)@file_get_contents(FNUPD_InstalledFile());
    return preg_match('/\bversion\s+([0-9]{4}\.[0-9]{2}\.[0-9]{2}\.[0-9]+)\b/', $contents, $match) ? $match[1] : "";
}

/**
 * @param int $time committer date of the commit (unix time)
 * @param int $count commits reachable from it, itself included
 * @return string e.g. 2026.12.11.236; the date in UTC, as the GitHub API
 *                gives it, so git and the API agree on the day
 */
function FNUPD_VersionNumber($time, $count)
{
    return gmdate("Y.m.d", $time) . ".$count";
}

/**
 * Version number of a commit of a checkout.
 *
 * @param string $worktree
 * @param string $rev commit, HEAD or FETCH_HEAD
 * @return string "" when it cannot be computed
 */
function FNUPD_Version($worktree, $rev)
{
    // a shallow clone lacks the old commits: the count would be wrong
    if (FNUPD_Git(array("rev-parse", "--is-shallow-repository"), $worktree, 20)['output'] !== "false")
    {
        return "";
    }
    $time = FNUPD_Git(array("log", "-1", "--format=%ct", $rev), $worktree, 20)['output'];
    $count = FNUPD_Git(array("rev-list", "--count", $rev), $worktree, 60)['output'];
    return (ctype_digit($time) && ctype_digit($count)) ? FNUPD_VersionNumber((int)$time, (int)$count) : "";
}

/**
 * Version number of the remote commit without a fetch: the commits to install
 * added to the installed number, the date of the newest one.
 *
 * @param string $installed version number of the installed commit
 * @param array|null $commits FNUPD_RemoteCommits()
 * @return string "" when it cannot be known
 */
function FNUPD_RemoteVersion($installed, $commits)
{
    if ($installed === "" || $commits === null || $commits['status'] !== "ahead" || $commits['head_time'] === 0)
    {
        return "";
    }
    $parts = explode(".", $installed);
    return FNUPD_VersionNumber($commits['head_time'], (int)end($parts) + $commits['ahead']);
}

/**
 * Commit of a ref, read from the files of the repository.
 *
 * @param array $repository
 * @param string $ref e.g. refs/heads/main
 * @return string "" when not found
 */
function FNUPD_ReadRef($repository, $ref)
{
    foreach (array($repository['gitdir'], $repository['commondir']) as $dir)
    {
        // Read directly: is_file() answers from the stat cache of PHP, and
        // git pack-refs removes the file of the ref.
        $value = @file_get_contents("$dir/$ref");
        if ($value !== false && trim($value) !== "")
        {
            return trim($value);
        }
    }
    $packed = @file("{$repository['commondir']}/packed-refs", FILE_IGNORE_NEW_LINES);
    foreach ((array)$packed as $line)
    {
        if (preg_match('/^([0-9a-f]{40,64}) (.+)$/', $line, $match) && $match[2] === $ref)
        {
            return $match[1];
        }
    }
    return "";
}

/**
 * Branch and commit checked out, read without git.
 *
 * @param array $repository
 * @return array branch ("" when detached), commit
 */
function FNUPD_ReadHead($repository)
{
    $head = trim((string)@file_get_contents("{$repository['gitdir']}/HEAD"));
    if (strpos($head, "ref: ") === 0)
    {
        $ref = trim(substr($head, 5));
        return array("branch" => preg_replace('#^refs/heads/#', "", $ref), "commit" => FNUPD_ReadRef($repository, $ref));
    }
    return array("branch" => "", "commit" => preg_match('/^[0-9a-f]{40,64}$/', $head) ? $head : "");
}

/**
 * The configuration of the repository (.git/config), sections as
 * 'remote "origin"' => array(...).
 *
 * @param array $repository
 * @return array
 */
function FNUPD_ReadConfig($repository)
{
    $config = @parse_ini_file("{$repository['commondir']}/config", true, INI_SCANNER_RAW);
    return is_array($config) ? $config : array();
}

/**
 * @param string $remote
 * @return bool true when $remote is an url, false for the name of a remote
 */
function FNUPD_IsUrl($remote)
{
    return strpos($remote, "://") !== false || preg_match('/^[^\/]+@[^\/]+:/', $remote);
}

/**
 * Remote and branch followed by the update.
 *
 * @global array $_FN
 * @param array|null $repository null without a .git: installed commit from
 *                   FNUPD_InstalledCommit(), remote and branch only from the
 *                   configuration
 * @return array branch (checked out), commit, remote (name or url), remote_branch,
 *               url ("" when unknown), error ("" when the settings are valid)
 */
function FNUPD_Settings($repository)
{
    global $_FN;
    $head = ($repository !== null) ? FNUPD_ReadHead($repository) : array("branch" => "", "commit" => FNUPD_InstalledCommit());
    $config = ($repository !== null) ? FNUPD_ReadConfig($repository) : array();
    $tracking = isset($config["branch \"{$head['branch']}\""]) ? $config["branch \"{$head['branch']}\""] : array();
    $remote = !empty($_FN['update_remote']) ? trim($_FN['update_remote']) : (isset($tracking['remote']) ? trim($tracking['remote'], "\" ") : "origin");
    if (!empty($_FN['update_branch']))
    {
        $remoteBranch = trim($_FN['update_branch']);
    }
    elseif (isset($tracking['merge']))
    {
        $remoteBranch = preg_replace('#^refs/heads/#', "", trim($tracking['merge'], "\" "));
    }
    else
    {
        $remoteBranch = $head['branch'];
    }
    $isUrl = FNUPD_IsUrl($remote);
    $url = $isUrl ? $remote : (isset($config["remote \"$remote\""]['url']) ? trim($config["remote \"$remote\""]['url'], "\" ") : "");
    $error = "";
    if ($repository === null && strpos($remote, "https://") !== 0)
    {
        $error = "without a .git update_remote must be an https url";
    }
    elseif ($repository === null && $head['commit'] === "")
    {
        $error = "the deploy has not recorded the installed version";
    }
    elseif ($isUrl && !preg_match('#^(https://[^\s]+|ssh://[^\s]+|[A-Za-z0-9._-]+@[A-Za-z0-9.-]+:[^\s]+)$#', $remote))
    {
        $error = "update_remote: only https:// and ssh urls";
    }
    elseif (!$isUrl && !preg_match('/^[A-Za-z0-9._][A-Za-z0-9._-]*$/', $remote))
    {
        $error = "update_remote: not a valid remote name";
    }
    elseif ($remoteBranch === "" || !preg_match('#^[A-Za-z0-9._][A-Za-z0-9._/-]*$#', $remoteBranch) || strpos($remoteBranch, "..") !== false)
    {
        $error = "update_branch: not a valid branch name";
    }
    return array(
        "branch" => $head['branch'],
        "commit" => $head['commit'],
        "remote" => $remote,
        "remote_branch" => $remoteBranch,
        "url" => $url,
        "error" => $error,
    );
}

/**
 * Paths of the submodules declared in .gitmodules.
 *
 * @param array $repository
 * @return array relative paths
 */
function FNUPD_Submodules($repository)
{
    $paths = array();
    $lines = @file("{$repository['worktree']}/.gitmodules", FILE_IGNORE_NEW_LINES);
    foreach ((array)$lines as $line)
    {
        if (preg_match('/^\s*path\s*=\s*(.+?)\s*$/', $line, $match))
        {
            $paths[] = $match[1];
        }
    }
    return $paths;
}

/**
 * Whether proc_open and git can be used.
 *
 * @return string "" when git runs, otherwise the reason
 */
function FNUPD_GitUnavailable()
{
    $disabled = array_map("trim", explode(",", (string)ini_get("disable_functions")));
    if (!function_exists("proc_open") || in_array("proc_open", $disabled))
    {
        return "proc_open is disabled";
    }
    $result = FNUPD_Git(array("--version"), sys_get_temp_dir(), 10);
    return ($result['code'] === 0) ? "" : "git is not installed or not in the PATH";
}

/**
 * Name of the owner of a file ("" when unknown).
 *
 * @param string $path
 * @return string
 */
function FNUPD_Owner($path)
{
    $uid = @fileowner($path);
    if ($uid === false || !function_exists("posix_getpwuid"))
    {
        return "";
    }
    $user = posix_getpwuid($uid);
    return isset($user['name']) ? $user['name'] : (string)$uid;
}

/**
 * When the checkout belongs to another user git refuses to read it
 * ("dubious ownership"): a global configuration of our own trusts only the
 * folders of this repository and of its submodules, for reading.
 *
 * @global array $_FN
 * @param array $repository
 */
function FNUPD_TrustRepository($repository)
{
    global $_FN;
    if (!function_exists("posix_geteuid") || @fileowner($repository['worktree']) === posix_geteuid())
    {
        FNUPD_GitEnvironment(array());
        return;
    }
    $config = "[safe]\n\tdirectory = " . str_replace("\\", "/", $repository['worktree']) . "\n";
    foreach (FNUPD_Submodules($repository) as $path)
    {
        $config .= "\tdirectory = " . str_replace("\\", "/", "{$repository['worktree']}/$path") . "\n";
    }
    $file = "{$_FN['datadir']}/_update/gitconfig";
    if (!is_dir(dirname($file)))
    {
        @mkdir(dirname($file), 0700, true);
    }
    if (@file_put_contents($file, $config) !== false)
    {
        FNUPD_GitEnvironment(array("GIT_CONFIG_GLOBAL" => realpath($file)));
    }
}

/**
 * The case of this installation and what is known without the network.
 *
 * @global array $_FN
 * @return array case (A, B, C, D), repository, settings, reason (why not A),
 *               owner, version, date and subject of the commit, changes
 *               (local changes, git status lines)
 */
function FNUPD_State()
{
    global $_FN;
    $state = array("case" => "D", "repository" => null, "settings" => null, "reason" => "", "owner" => "", "version" => "", "date" => "", "subject" => "", "changes" => array());
    $repository = FNUPD_Target();
    if ($repository === null)
    {
        $state['reason'] = "no .git";
        if (!empty($_FN['update_remote']) || FNUPD_InstalledCommit() !== "")
        {
            $state['settings'] = FNUPD_Settings(null);
            $state['version'] = FNUPD_InstalledVersion();
        }
        return $state;
    }
    $state['repository'] = $repository;
    $state['settings'] = FNUPD_Settings($repository);
    $state['owner'] = FNUPD_Owner($repository['worktree']);
    $unavailable = FNUPD_GitUnavailable();
    if ($unavailable !== "")
    {
        $state['case'] = "C";
        $state['reason'] = $unavailable;
        return $state;
    }
    FNUPD_TrustRepository($repository);
    $state['version'] = FNUPD_Version($repository['worktree'], "HEAD");
    $log = FNUPD_Git(array("log", "-1", "--format=%ci%n%s"), $repository['worktree'], 20);
    if ($log['code'] === 0)
    {
        $lines = explode("\n", $log['output'], 2);
        $state['date'] = $lines[0];
        $state['subject'] = isset($lines[1]) ? $lines[1] : "";
    }
    $status = FNUPD_Git(array("--no-optional-locks", "status", "--porcelain", "--untracked-files=no"), $repository['worktree'], 60);
    if ($status['code'] === 0 && $status['output'] !== "")
    {
        $state['changes'] = explode("\n", $status['output']);
    }
    $writable = is_writable($repository['worktree']) && is_writable($repository['gitdir']) && is_writable("{$repository['commondir']}/objects");
    if (function_exists("posix_geteuid") && @fileowner($repository['worktree']) !== posix_geteuid())
    {
        $writable = false;
    }
    $enabled = !isset($_FN['enable_updates']) || !empty($_FN['enable_updates']);
    if ($state['settings']['error'] !== "")
    {
        $state['case'] = "B";
        $state['reason'] = $state['settings']['error'];
    }
    elseif (!$writable)
    {
        $state['case'] = "B";
        $state['reason'] = "the checkout belongs to another user or is not writable";
    }
    elseif (!$enabled)
    {
        $state['case'] = "B";
        $state['reason'] = "\$_FN['enable_updates'] is off";
    }
    else
    {
        $state['case'] = "A";
    }
    return $state;
}

/**
 * Commit of a branch in a refs advertisement of the smart HTTP protocol.
 *
 * @param string $body answer of <url>/info/refs?service=git-upload-pack
 * @param string $branch
 * @return string "" when not found
 */
function FNUPD_ParseRefs($body, $branch)
{
    // Each line starts with its length in 4 hex digits, right before the hash
    $pattern = '/[0-9a-f]{4}([0-9a-f]{40}|[0-9a-f]{64}) refs\/heads\/' . preg_quote($branch, '/') . '(?:\x00|\n)/';
    return preg_match($pattern, (string)$body, $match) ? $match[1] : "";
}

/**
 * GET of an https url, with curl or allow_url_fopen.
 *
 * @param string $url
 * @param string $userAgent
 * @return string|false false when it cannot be read or the status is not 200
 */
function FNUPD_HttpGet($url, $userAgent)
{
    if (function_exists("curl_init"))
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, array(CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_USERAGENT => $userAgent, CURLOPT_FOLLOWLOCATION => true));
        $body = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        if (PHP_VERSION_ID < 80000) curl_close($curl);
        return ($status == 200) ? $body : false;
    }
    if (ini_get("allow_url_fopen"))
    {
        return @file_get_contents($url, false, stream_context_create(array("http" => array("timeout" => 20, "user_agent" => $userAgent))));
    }
    return false;
}

/**
 * Owner and name of a repository on github.com.
 *
 * @param string $url
 * @return array|null owner, repo
 */
function FNUPD_GitHubRepo($url)
{
    if (!preg_match('#^https://github\.com/([A-Za-z0-9_.-]+)/([A-Za-z0-9_.-]+?)(\.git)?/?$#', (string)$url, $match))
    {
        return null;
    }
    return array("owner" => $match[1], "repo" => $match[2]);
}

/**
 * Commits between the installed version and the remote one, without git:
 * only for repositories on github.com (compare API, no key: 60 requests an
 * hour for each address of the server).
 *
 * @param array $settings FNUPD_Settings()
 * @param string $remoteCommit
 * @return array|null null when the host is not supported; else status
 *               (ahead: commits to install, behind, diverged, identical),
 *               incoming (commits "hash date author: subject", newest first,
 *               at most 100), ahead (number of commits to install), head_time
 *               (committer date of the remote commit, 0 when the API did not
 *               list it: it lists at most 250 commits), submodules
 *               ("path old -> new"), link (web page of the changes), error
 */
function FNUPD_RemoteCommits($settings, $remoteCommit)
{
    $github = FNUPD_GitHubRepo($settings['url']);
    if ($github === null)
    {
        return null;
    }
    $range = rawurlencode($settings['commit']) . "..." . rawurlencode($remoteCommit);
    $result = array("status" => "", "incoming" => array(), "ahead" => 0, "head_time" => 0, "submodules" => array(), "error" => "",
        "link" => "https://github.com/{$github['owner']}/{$github['repo']}/compare/$range");
    $body = FNUPD_HttpGet("https://api.github.com/repos/{$github['owner']}/{$github['repo']}/compare/$range", "FINIS");
    $data = ($body === false) ? null : json_decode($body, true);
    if (!is_array($data) || !isset($data['status']))
    {
        $result['error'] = "the list of the commits could not be read";
        return $result;
    }
    $result['status'] = $data['status'];
    $result['ahead'] = isset($data['ahead_by']) ? (int)$data['ahead_by'] : 0;
    $listed = isset($data['commits']) ? $data['commits'] : array();
    if (count($listed) > 0 && count($listed) >= $result['ahead'])
    {
        $result['head_time'] = (int)strtotime(end($listed)['commit']['committer']['date']);
    }
    foreach (array_reverse(isset($data['commits']) ? $data['commits'] : array()) as $commit)
    {
        $subject = strtok((string)$commit['commit']['message'], "\n");
        $result['incoming'][] = substr($commit['sha'], 0, 7) . " " . str_replace(array("T", "Z"), array(" ", " UTC"), $commit['commit']['committer']['date']) . " {$commit['commit']['author']['name']}: $subject";
    }
    $result['incoming'] = array_slice($result['incoming'], 0, 100);
    foreach (isset($data['files']) ? $data['files'] : array() as $file)
    {
        // a submodule moved to another commit: "-Subproject commit <old>" "+Subproject commit <new>"
        if (isset($file['patch']) && preg_match('/^-Subproject commit ([0-9a-f]+)$.*^\+Subproject commit ([0-9a-f]+)$/ms', $file['patch'], $sub))
        {
            $result['submodules'][] = $file['filename'] . " " . substr($sub[1], 0, 7) . " -> " . substr($sub[2], 0, 7);
        }
    }
    return $result;
}

/**
 * Commit of the followed branch on the remote.
 *
 * With git: ls-remote, which writes nothing, so it works in case B too.
 * Without git: the first request of the smart HTTP protocol, https only.
 *
 * @param array $state FNUPD_State()
 * @return array commit ("" on error), error
 */
function FNUPD_RemoteHead($state)
{
    $settings = $state['settings'];
    if ($state['case'] === "A" || $state['case'] === "B")
    {
        $result = FNUPD_Git(array("ls-remote", $settings['remote'], "refs/heads/{$settings['remote_branch']}"), $state['repository']['worktree'], 60);
        if ($result['code'] !== 0)
        {
            return array("commit" => "", "error" => $result['error']);
        }
        return array("commit" => preg_match('/^([0-9a-f]{40,64})/', $result['output'], $match) ? $match[1] : "", "error" => "");
    }
    if (strpos($settings['url'], "https://") !== 0)
    {
        return array("commit" => "", "error" => "without git only an https remote can be checked");
    }
    $body = FNUPD_HttpGet(preg_replace('#/+$#', "", $settings['url']) . "/info/refs?service=git-upload-pack", "git/2.0 (FINIS)");
    if ($body === false)
    {
        return array("commit" => "", "error" => "the remote cannot be reached");
    }
    $commit = FNUPD_ParseRefs($body, $settings['remote_branch']);
    return array("commit" => $commit, "error" => ($commit === "") ? "branch not found on the remote" : "");
}

/**
 * FINIS as a submodule: its installed commit compared with the head of its
 * own remote. The update installs the commit recorded by the repository that
 * contains FINIS, so a newer FINIS arrives only after that repository records
 * it (the page said "up to date" while FINIS had newer commits).
 *
 * @global array $_FN
 * @param array $state FNUPD_State()
 * @return array|null null when FINIS is not a submodule of the repository to
 *               update or its followed branch is not known; else path (of the
 *               submodule), commit (installed), remote_commit ("" on error),
 *               error, commits (FNUPD_RemoteCommits(), null when the commits
 *               are equal or the host is not github.com)
 */
function FNUPD_SubmoduleState($state)
{
    global $_FN;
    $container = $state['repository'];
    $finis = FNUPD_FindRepository($_FN['src_finis']);
    if ($container === null || $finis === null || !$finis['submodule'] || $finis['worktree'] === $container['worktree'])
    {
        return null;
    }
    // the default branch of its remote, recorded by the clone of the submodule
    $originHead = trim((string)@file_get_contents("{$finis['commondir']}/refs/remotes/origin/HEAD"));
    if (!preg_match('#^ref: refs/remotes/origin/([A-Za-z0-9._/-]+)$#', $originHead, $match))
    {
        return null;
    }
    $config = FNUPD_ReadConfig($finis);
    $settings = array(
        "branch" => "",
        "commit" => FNUPD_ReadHead($finis)['commit'],
        "remote" => "origin",
        "remote_branch" => $match[1],
        "url" => isset($config['remote "origin"']['url']) ? trim($config['remote "origin"']['url'], "\" ") : "",
        "error" => "",
    );
    $remote = FNUPD_RemoteHead(array("case" => $state['case'], "settings" => $settings, "repository" => $finis));
    $result = array(
        "path" => ltrim(substr($finis['worktree'], strlen($container['worktree'])), "/\\"),
        "commit" => $settings['commit'],
        "remote_commit" => $remote['commit'],
        "error" => $remote['error'],
        "commits" => null,
    );
    if ($remote['commit'] !== "" && $remote['commit'] !== $settings['commit'])
    {
        $result['commits'] = FNUPD_RemoteCommits($settings, $remote['commit']);
    }
    return $result;
}

/**
 * Fetch the followed branch (case A) and describe what would come.
 *
 * @param array $state
 * @return array error, incoming (commits "hash date author subject"),
 *               fastforward (bool), submodules (changed pointers "path old new"),
 *               commit and version of the remote
 */
function FNUPD_Fetch($state)
{
    $worktree = $state['repository']['worktree'];
    $settings = $state['settings'];
    $result = array("error" => "", "incoming" => array(), "fastforward" => false, "submodules" => array(), "commit" => "", "version" => "");
    $fetch = FNUPD_Git(array("fetch", "--no-tags", $settings['remote'], $settings['remote_branch']), $worktree, 300);
    if ($fetch['code'] !== 0)
    {
        $result['error'] = $fetch['error'];
        return $result;
    }
    $result['commit'] = FNUPD_Git(array("rev-parse", "FETCH_HEAD"), $worktree, 20)['output'];
    $result['version'] = FNUPD_Version($worktree, "FETCH_HEAD");
    $log = FNUPD_Git(array("log", "-n", "100", "--format=%h %ci %an: %s", "HEAD..FETCH_HEAD"), $worktree, 60);
    $result['incoming'] = ($log['output'] === "") ? array() : explode("\n", $log['output']);
    $result['fastforward'] = FNUPD_Git(array("merge-base", "--is-ancestor", "HEAD", "FETCH_HEAD"), $worktree, 60)['code'] === 0;
    $diff = FNUPD_Git(array("diff-tree", "-r", "HEAD", "FETCH_HEAD"), $worktree, 60);
    foreach (explode("\n", $diff['output']) as $line)
    {
        // :160000 160000 <old> <new> M<TAB>path = a submodule moved to another commit
        if (preg_match('/^:160000 160000 ([0-9a-f]+) ([0-9a-f]+) \w+\t(.+)$/', $line, $match))
        {
            $result['submodules'][] = $match[3] . " " . substr($match[1], 0, 7) . " -> " . substr($match[2], 0, 7);
        }
    }
    return $result;
}

/**
 * Fast forward to the followed branch, then the submodules (case A).
 *
 * @param array $state
 * @return array error, old, new (commits), old_version, new_version,
 *               submodules_error
 */
function FNUPD_Update($state)
{
    $worktree = $state['repository']['worktree'];
    $settings = $state['settings'];
    $old = FNUPD_Git(array("rev-parse", "HEAD"), $worktree, 20)['output'];
    $result = array("error" => "", "old" => $old, "new" => $old, "old_version" => $state['version'], "new_version" => "", "submodules_error" => "");
    $fetch = FNUPD_Git(array("fetch", "--no-tags", $settings['remote'], $settings['remote_branch']), $worktree, 300);
    if ($fetch['code'] !== 0)
    {
        $result['error'] = $fetch['error'];
        return $result;
    }
    $merge = FNUPD_Git(array("merge", "--ff-only", "FETCH_HEAD"), $worktree, 300);
    if ($merge['code'] !== 0)
    {
        $result['error'] = trim($merge['error'] . "\n" . $merge['output']);
        return $result;
    }
    $result['new'] = FNUPD_Git(array("rev-parse", "HEAD"), $worktree, 20)['output'];
    $result['new_version'] = FNUPD_Version($worktree, "HEAD");
    if (count(FNUPD_Submodules($state['repository'])) > 0)
    {
        $submodules = FNUPD_Git(array("submodule", "update", "--init", "--recursive"), $worktree, 600);
        if ($submodules['code'] !== 0)
        {
            $result['submodules_error'] = $submodules['error'];
        }
    }
    return $result;
}

/**
 * Commands to update from a shell, with the real paths.
 *
 * @param array $state
 * @return string
 */
function FNUPD_Commands($state)
{
    $settings = $state['settings'];
    $lines = array("cd " . escapeshellarg($state['repository']['worktree']));
    $lines[] = "git pull --ff-only " . escapeshellarg($settings['remote']) . " " . escapeshellarg($settings['remote_branch']);
    if (count(FNUPD_Submodules($state['repository'])) > 0)
    {
        $lines[] = "git submodule update --init --recursive";
    }
    return implode("\n", $lines);
}

/**
 * Commands to go back to a commit, shown after an update and never run by
 * the page: --keep refuses to lose local changes.
 *
 * @param array $state
 * @param string $commit
 * @return string
 */
function FNUPD_RollbackCommands($state, $commit)
{
    $lines = array("cd " . escapeshellarg($state['repository']['worktree']), "git reset --keep " . escapeshellarg($commit));
    if (count(FNUPD_Submodules($state['repository'])) > 0)
    {
        $lines[] = "git submodule update --init --recursive";
    }
    return implode("\n", $lines);
}
