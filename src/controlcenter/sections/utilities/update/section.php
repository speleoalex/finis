<?php

/**
 * Updates of FINIS.
 *
 * - Git (git.php): installed version, version available on the remote, update
 *   by fast forward when PHP can write the checkout, otherwise the commands to
 *   run on the server.
 * - Files of FINIS copied into the site (css, javascripts, images, templates),
 *   compared with FINIS through the register of
 *   src/include/functions_copiedfiles.inc.php: outdated copies are refreshed;
 *   for the others the administrator keeps the copy of the site or replaces
 *   it with the FINIS file (the replaced copy is saved in
 *   {datadir}/_backup/copied_files/).
 *
 * @package Finis_controlcenter
 * @license http://opensource.org/licenses/gpl-license.php GNU General Public License
 */
defined('_FNEXEC') or die('Restricted access');
global $_FN;
if (!FN_IsAdmin())
{
    echo FNCC_UI_Alert(FN_Translate("operation is not permitted"), "danger");
    return;
}
require_once __DIR__ . "/git.php";
require_once __DIR__ . "/archive.php";
$opt = FN_GetParam("opt", $_GET, "html");
$formaction = "?fnapp=controlcenter&amp;opt=" . urlencode($opt);
$token = hash_hmac("sha256", "copied_files|" . $_FN['user'], FN_GetSiteSecret());
$statusText = array(
    "outdated" => FN_Translate("outdated: FINIS changed it, the copy was not edited"),
    "customized" => FN_Translate("edited in the site"),
    "conflict" => FN_Translate("edited in the site and changed in FINIS"),
    "unknown" => FN_Translate("different from FINIS: copied by an older version or edited, it is not known which"),
);
$caseText = array(
    "A" => FN_Translate("FINIS can be updated from this page"),
    "B" => FN_Translate("this page cannot update FINIS: run the commands below on the server"),
    "C" => FN_Translate("PHP cannot run git: run the commands below on the server"),
    "D" => FN_Translate("FINIS is not a git checkout: it is updated by uploading its files"),
);

/**
 * @param array $files FN_CopiedFilesFind()
 * @return array path => status
 */
$readStatus = function ($files)
{
    $status = array();
    foreach ($files as $relPath => $paths)
    {
        $status[$relPath] = FN_CopiedFileStatus($paths['source'], $paths['copy'], $relPath);
    }
    return $status;
};

/**
 * Refresh every outdated copy.
 *
 * @return array done, failed
 */
$updateOutdated = function ($files, $status)
{
    $result = array("done" => 0, "failed" => 0);
    foreach ($status as $path => $state)
    {
        if ($state === "outdated")
        {
            FN_CopiedFileReplace($files[$path]['source'], $files[$path]['copy'], $path, false) ? $result['done']++ : $result['failed']++;
        }
    }
    return $result;
};

/**
 * A form with one button posting an action.
 */
$actionButton = function ($name, $action, $label, $relPath = "", $variant = "") use ($formaction, $token)
{
    return "<form method=\"post\" action=\"$formaction\" style=\"display:inline\">"
        . "<input type=\"hidden\" name=\"copied_token\" value=\"" . FNCC_UI_Escape($token) . "\" />"
        . "<input type=\"hidden\" name=\"copied_file\" value=\"" . FNCC_UI_Escape($relPath) . "\" />"
        . FNCC_UI_Button($label, array("type" => "submit", "name" => $name, "value" => $action, "variant" => $variant))
        . "</form> ";
};

/**
 * "2026.12.11.236 (568b14a)", only the short hash when the number is not known.
 */
$versionLabel = function ($version, $commit)
{
    $short = substr($commit, 0, 7);
    return ($version !== "") ? "$version ($short)" : $short;
};

$pre = function ($text)
{
    return "<pre style=\"white-space:pre-wrap;overflow-wrap:anywhere\"><code>" . FNCC_UI_Escape($text) . "</code></pre>";
};

$html = "";
$validToken = hash_equals($token, (string)FN_GetParam("copied_token", $_POST));
$gitAction = FN_GetParam("git_action", $_POST, "html");
$action = FN_GetParam("copied_action", $_POST, "html");
if (($gitAction != "" || $action != "") && !$validToken)
{
    $html .= FNCC_UI_Alert(FN_Translate("invalid request, reload the page and try again"), "danger");
    $gitAction = "";
    $action = "";
}

//--------------------------- git ---------------------------------------------->
$git = FNUPD_State();
$checkHtml = "";
if ($gitAction != "" && $git['settings'] !== null && $git['settings']['error'] === "")
{
    $lockFile = "{$_FN['datadir']}/_update/lock";
    if (!is_dir(dirname($lockFile)))
    {
        @mkdir(dirname($lockFile), 0700, true);
    }
    $lock = @fopen($lockFile, "c");
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB))
    {
        $html .= FNCC_UI_Alert(FN_Translate("another update is running, try again later"), "warning");
    }
    elseif ($gitAction == "check" && $git['case'] === "A")
    {
        $fetch = FNUPD_Fetch($git);
        if ($fetch['error'] !== "")
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("the remote cannot be reached"), "danger") . $pre($fetch['error']);
        }
        elseif (count($fetch['incoming']) == 0)
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("FINIS is up to date") . ": " . $versionLabel($git['version'], $git['settings']['commit']), "success");
        }
        elseif (!$fetch['fastforward'])
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("the update cannot be a fast forward: the installed version has commits that are not on the remote"), "danger") . $pre(implode("\n", $fetch['incoming']));
        }
        else
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("a new version is available") . ": " . $versionLabel($git['version'], $git['settings']['commit']) . " → " . $versionLabel($fetch['version'], $fetch['commit']), "warning");
            $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("commits to install")) . ": " . count($fetch['incoming']) . "</p>" . $pre(implode("\n", $fetch['incoming']));
            if (count($fetch['submodules']) > 0)
            {
                $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("submodules that change version")) . "</p>" . $pre(implode("\n", $fetch['submodules']));
            }
            $checkHtml .= $actionButton("git_action", "update", FN_Translate("update now"), "", "primary");
        }
    }
    elseif ($gitAction == "check")
    {
        $remote = FNUPD_RemoteHead($git);
        if ($remote['error'] !== "")
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("the remote cannot be reached"), "danger") . $pre($remote['error']);
        }
        elseif ($remote['commit'] === $git['settings']['commit'])
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("FINIS is up to date") . ": " . $versionLabel($git['version'], $git['settings']['commit']), "success");
        }
        elseif ($git['case'] === "B" && FNUPD_Git(array("merge-base", "--is-ancestor", $remote['commit'], "HEAD"), $git['repository']['worktree'], 30)['code'] === 0)
        {
            $checkHtml .= FNCC_UI_Alert(FN_Translate("the installed version is ahead of the remote"), "info");
        }
        else
        {
            // without a fetch the commits come from the host (github.com only)
            $commits = FNUPD_RemoteCommits($git['settings'], $remote['commit']);
            if ($commits !== null && $commits['status'] === "behind")
            {
                $checkHtml .= FNCC_UI_Alert(FN_Translate("the installed version is ahead of the remote"), "info");
            }
            elseif ($commits !== null && $commits['status'] === "diverged")
            {
                $checkHtml .= FNCC_UI_Alert(FN_Translate("the update cannot be a fast forward: the installed version has commits that are not on the remote"), "danger");
            }
            else
            {
                $checkHtml .= FNCC_UI_Alert(FN_Translate("a new version is available") . ": " . $versionLabel($git['version'], $git['settings']['commit']) . " → " . $versionLabel(FNUPD_RemoteVersion($git['version'], $commits), $remote['commit']), "warning");
            }
            if ($commits !== null && $commits['error'] !== "")
            {
                $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate($commits['error'])) . "</p>";
            }
            elseif ($commits !== null && $commits['status'] === "ahead")
            {
                $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("commits to install")) . ": " . count($commits['incoming']) . "</p>" . $pre(implode("\n", $commits['incoming']));
                if (count($commits['submodules']) > 0)
                {
                    $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("submodules that change version")) . "</p>" . $pre(implode("\n", $commits['submodules']));
                }
                if ($git['case'] === "D")
                {
                    $unavailable = FNUPD_ArchiveUnavailable($git);
                    $checkHtml .= ($unavailable === "")
                        ? "<p>" . FNCC_UI_Escape(FN_Translate("update now downloads the new version from GitHub and replaces the files that changed; the files edited in the site are saved first")) . "</p>"
                        . $actionButton("git_action", "update", FN_Translate("update now"), "", "primary")
                        : "<p>" . FNCC_UI_Escape(FN_Translate("this page cannot install it") . ": " . FN_Translate($unavailable)) . "</p>";
                }
            }
            if ($commits !== null)
            {
                $checkHtml .= "<p><a href=\"" . FNCC_UI_Escape($commits['link']) . "\" target=\"_blank\" rel=\"noopener\">" . FNCC_UI_Escape(FN_Translate("see the changes")) . "</a></p>";
            }
        }
    }
    elseif ($gitAction == "update" && $git['case'] === "D")
    {
        $update = FNUPD_ArchiveUpdate($git);
        $changed = $update['replaced'] + $update['deleted'] > 0;
        if ($changed)
        {
            FN_LogEvent("FINIS updated from archives from {$update['old']} to {$update['new']} in {$update['root']} by {$_FN['user']}: {$update['replaced']} files replaced, {$update['deleted']} deleted, " . count($update['saved']) . " saved in {$update['backup']}" . (count($update['failed']) ? ", " . count($update['failed']) . " not written" : ""), "update");
            if (function_exists("FN_ClearCache"))
            {
                FN_ClearCache();
            }
            if (function_exists("opcache_reset"))
            {
                @opcache_reset();
            }
        }
        if ($update['error'] !== "")
        {
            $html .= FNCC_UI_Alert(FN_Translate($changed ? "the update is not complete" : "the update failed, nothing was changed"), "danger") . $pre(FN_Translate($update['error']));
        }
        else
        {
            $html .= FNCC_UI_Alert(FN_Translate("FINIS has been updated") . ": " . $versionLabel($update['old_version'], $update['old']) . " → " . $versionLabel($update['new_version'], $update['new']), "success");
        }
        if ($changed)
        {
            $html .= "<p>" . FNCC_UI_Escape(FN_Translate("files replaced") . ": {$update['replaced']}, " . FN_Translate("deleted", "aa") . ": {$update['deleted']}") . "</p>";
        }
        if (count($update['saved']) > 0)
        {
            $html .= "<p>" . FNCC_UI_Escape(FN_Translate("files edited in the site, saved before being changed, in")) . " <code>" . FNCC_UI_Escape(preg_replace('#^\./#', "", $update['backup'])) . "</code></p>" . $pre(implode("\n", $update['saved']));
        }
        $git = FNUPD_State();
    }
    elseif ($gitAction == "update" && $git['case'] === "A")
    {
        $update = FNUPD_Update($git);
        if ($update['error'] !== "")
        {
            $html .= FNCC_UI_Alert(FN_Translate("the update failed, nothing was changed"), "danger") . $pre($update['error']);
        }
        else
        {
            FN_LogEvent("FINIS updated from {$update['old']} to {$update['new']} in {$git['repository']['worktree']} by {$_FN['user']}", "update");
            if (function_exists("FN_ClearCache"))
            {
                FN_ClearCache();
            }
            if (function_exists("opcache_reset"))
            {
                @opcache_reset();
            }
            $html .= FNCC_UI_Alert(FN_Translate("FINIS has been updated") . ": " . $versionLabel($update['old_version'], $update['old']) . " → " . $versionLabel($update['new_version'], $update['new']), "success");
            if ($update['submodules_error'] !== "")
            {
                $html .= FNCC_UI_Alert(FN_Translate("the submodules could not be updated: run the commands below on the server"), "danger") . $pre($update['submodules_error']) . $pre(FNUPD_Commands($git));
            }
            $html .= "<p>" . FNCC_UI_Escape(FN_Translate("to go back to the previous version") . ": " . $versionLabel($update['old_version'], $update['old'])) . "</p>" . $pre(FNUPD_RollbackCommands($git, $update['old']));
            $git = FNUPD_State();
        }
    }
    if ($lock)
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// FINIS as a submodule: the check above compares the containing repository,
// which may record an older FINIS than the one on its own remote
$submodule = ($gitAction == "check" && $checkHtml !== "") ? FNUPD_SubmoduleState($git) : null;
if ($submodule !== null && $submodule['error'] !== "")
{
    $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("the repository of FINIS cannot be reached") . ": " . FN_Translate($submodule['error'])) . "</p>";
}
elseif ($submodule !== null && $submodule['remote_commit'] !== $submodule['commit']
    && !($submodule['commits'] !== null && in_array($submodule['commits']['status'], array("behind", "identical"), true)))
{
    $commits = $submodule['commits'];
    $checkHtml .= FNCC_UI_Alert(FN_Translate("the repository of FINIS has a newer version than the one recorded by the repository that contains it: this page installs it only after that repository records it") . ": " . substr($submodule['commit'], 0, 7) . " → " . substr($submodule['remote_commit'], 0, 7), "warning");
    if ($commits !== null && $commits['status'] === "ahead")
    {
        $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("commits of FINIS not yet recorded")) . ": " . $commits['ahead'] . "</p>" . $pre(implode("\n", $commits['incoming']));
    }
    $checkHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("to record it, in a clone of the repository that contains FINIS")) . ":</p>"
        . $pre(implode("\n", array(
            "git submodule update --remote " . escapeshellarg($submodule['path']),
            "git add " . escapeshellarg($submodule['path']),
            "git commit -m " . escapeshellarg($submodule['path'] . ": " . substr($submodule['remote_commit'], 0, 7)),
            "git push",
        )));
}

$rows = array();
$rows[] = array(FNCC_UI_Escape(FN_Translate("status")), FNCC_UI_Escape($caseText[$git['case']]));
if ($git['reason'] !== "" && $git['case'] !== "D")
{
    $rows[] = array(FNCC_UI_Escape(FN_Translate("reason")), FNCC_UI_Escape(FN_Translate($git['reason'])));
}
if ($git['case'] === "D" && $git['settings'] !== null && $git['settings']['error'] !== "")
{
    $rows[] = array(FNCC_UI_Escape(FN_Translate("reason")), FNCC_UI_Escape(FN_Translate($git['settings']['error'])));
}
if ($git['settings'] !== null)
{
    $settings = $git['settings'];
    if ($git['repository'] !== null)
    {
        $rows[] = array(FNCC_UI_Escape(FN_Translate("repository")), "<code>" . FNCC_UI_Escape($git['repository']['worktree']) . "</code>" . ($git['owner'] !== "" ? " (" . FNCC_UI_Escape(FN_Translate("owner", "aa")) . ": " . FNCC_UI_Escape($git['owner']) . ")" : ""));
    }
    $rows[] = array(FNCC_UI_Escape(FN_Translate("installed version")), ($git['version'] !== "" ? "<strong>" . FNCC_UI_Escape($git['version']) . "</strong> " : "") . "<code>" . FNCC_UI_Escape(substr($settings['commit'], 0, 7)) . "</code> " . FNCC_UI_Escape(trim($git['date'] . " " . $git['subject'])));
    $rows[] = array(FNCC_UI_Escape(FN_Translate("followed branch")), "<code>" . FNCC_UI_Escape($settings['remote'] . " " . $settings['remote_branch']) . "</code>" . ($settings['url'] !== "" && $settings['url'] !== $settings['remote'] ? " " . FNCC_UI_Escape($settings['url']) : ""));
}
$gitHtml = "<div class=\"fncc-tablewrap\"><table class=\"fncc-table\"><tbody>";
foreach ($rows as $row)
{
    $gitHtml .= "<tr><th scope=\"row\">{$row[0]}</th><td>{$row[1]}</td></tr>";
}
$gitHtml .= "</tbody></table></div>";
if (count($git['changes']) > 0)
{
    $gitHtml .= FNCC_UI_Alert(FN_Translate("files changed on the server and not committed: git refuses the update if the incoming commits touch them"), "warning") . $pre(implode("\n", $git['changes']));
}
$gitHtml .= $checkHtml;
if ($git['settings'] !== null && $git['settings']['error'] === "")
{
    $gitHtml .= $actionButton("git_action", "check", FN_Translate("check for updates"));
}
if ($git['settings'] !== null && $git['case'] === "D")
{
    $gitHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("after uploading the files of a new version, the deploy writes its commit in")) . " <code>" . FNCC_UI_Escape(preg_replace('#^\./#', "", FNUPD_InstalledFile())) . "</code></p>";
}
if ($git['case'] === "B" || $git['case'] === "C")
{
    $gitHtml .= "<p>" . FNCC_UI_Escape(FN_Translate("commands to run on the server")) . ($git['owner'] !== "" ? " (" . FNCC_UI_Escape(FN_Translate("as user", "aa")) . " <code>" . FNCC_UI_Escape($git['owner']) . "</code>)" : "") . "</p>" . $pre(FNUPD_Commands($git));
}
$html .= FNCC_UI_Card("FINIS", $gitHtml);

//--------------------------- copied files ------------------------------------->
if (realpath($_FN['src_finis']) === realpath($_FN['src_application']))
{
    echo $html . FNCC_UI_Alert(FN_Translate("the site runs inside the FINIS folder: no file is copied"));
    return;
}
FN_CopiedFilesRegister();
$files = FN_CopiedFilesFind();
$status = $readStatus($files);
if ($gitAction == "update")
{
    // The files of FINIS have just changed: the untouched copies follow.
    $result = $updateOutdated($files, $status);
    if ($result['done'] > 0)
    {
        $html .= FNCC_UI_Alert(FN_Translate("update the outdated files") . ": " . $result['done'], "success");
    }
    $status = $readStatus($files);
}
if ($action != "")
{
    $relPath = (string)FN_GetParam("copied_file", $_POST);
    $result = array("done" => 0, "failed" => 0);
    // Only paths found by the scan are accepted: the posted value never
    // builds a path by itself.
    if ($action == "update_outdated")
    {
        $result = $updateOutdated($files, $status);
    }
    elseif (isset($files[$relPath], $status[$relPath]) && $status[$relPath] !== "current")
    {
        if ($action == "replace")
        {
            FN_CopiedFileReplace($files[$relPath]['source'], $files[$relPath]['copy'], $relPath, true) ? $result['done']++ : $result['failed']++;
        }
        elseif ($action == "keep")
        {
            // The copy stays as it is and counts as edited: the next change of
            // the FINIS file shows it again, as a conflict.
            FN_CopiedFilesSet(array($relPath => array("source" => sha1_file($files[$relPath]['source'])))) ? $result['done']++ : $result['failed']++;
        }
    }
    if ($result['done'] > 0)
    {
        FN_LogEvent("copied files: $action " . ($action == "update_outdated" ? "({$result['done']} files)" : $relPath) . " by {$_FN['user']}", "update");
        $html .= FNCC_UI_Alert(FN_Translate("done") . ": {$result['done']}", "success");
    }
    if ($result['failed'] > 0)
    {
        $html .= FNCC_UI_Alert(FN_Translate("files that could not be written") . ": {$result['failed']}", "danger");
    }
    $status = $readStatus($files);
}
if (!is_writable($_FN['datadir']))
{
    $html .= FNCC_UI_Alert(FN_Translate("the data folder is not writable: the register of the copied files cannot be saved"), "danger");
}
$counts = array_count_values($status);
$summary = array();
$summary[] = array(FNCC_UI_Escape(FN_Translate("copies of FINIS files in the site")), count($files));
$summary[] = array(FNCC_UI_Escape(FN_Translate("up to date")), isset($counts['current']) ? $counts['current'] : 0);
foreach ($statusText as $state => $text)
{
    $summary[] = array(FNCC_UI_Escape($text), isset($counts[$state]) ? $counts[$state] : 0);
}
$html .= FNCC_UI_Card(FN_Translate("files copied from FINIS"), FNCC_UI_Table(array(FN_Translate("status"), FN_Translate("files")), $summary));

$rows = array();
foreach ($status as $relPath => $state)
{
    if ($state === "current")
    {
        continue;
    }
    $buttons = $actionButton("copied_action", "replace", FN_Translate("replace with the FINIS file"), $relPath, $state === "outdated" ? "primary" : "");
    if ($state !== "customized")
    {
        $buttons .= $actionButton("copied_action", "keep", FN_Translate("keep the copy of the site"), $relPath);
    }
    $rows[] = array("<code>" . FNCC_UI_Escape($relPath) . "</code>", FNCC_UI_Escape($statusText[$state]), $buttons);
}
$toolbar = empty($counts['outdated']) ? "" : $actionButton("copied_action", "update_outdated", FN_Translate("update the outdated files") . " (" . $counts['outdated'] . ")", "", "primary");
$html .= FNCC_UI_Card(FN_Translate("files different from FINIS"), FNCC_UI_Table(array(FN_Translate("file"), FN_Translate("status"), ""), $rows, FN_Translate("every copy is equal to its FINIS file")), $toolbar);
echo $html;
