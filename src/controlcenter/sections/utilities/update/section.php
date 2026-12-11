<?php

/**
 * Updates: the files of FINIS copied into the site (css, javascripts, images,
 * templates) compared with FINIS, through the register of
 * src/include/functions_copiedfiles.inc.php. Outdated copies are refreshed;
 * for the others the administrator keeps the copy of the site or replaces it
 * with the FINIS file (the replaced copy is saved in
 * {datadir}/_backup/copied_files/).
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
$opt = FN_GetParam("opt", $_GET, "html");
$formaction = "?fnapp=controlcenter&amp;opt=" . urlencode($opt);
$token = hash_hmac("sha256", "copied_files|" . $_FN['user'], FN_GetSiteSecret());
$statusText = array(
    "outdated" => FN_Translate("outdated: FINIS changed it, the copy was not edited"),
    "customized" => FN_Translate("edited in the site"),
    "conflict" => FN_Translate("edited in the site and changed in FINIS"),
    "unknown" => FN_Translate("different from FINIS: copied by an older version or edited, it is not known which"),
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
 * A form with one button posting an action on one file or on all of them.
 */
$actionButton = function ($action, $label, $relPath, $variant = "") use ($formaction, $token)
{
    return "<form method=\"post\" action=\"$formaction\" style=\"display:inline\">"
        . "<input type=\"hidden\" name=\"copied_token\" value=\"" . FNCC_UI_Escape($token) . "\" />"
        . "<input type=\"hidden\" name=\"copied_file\" value=\"" . FNCC_UI_Escape($relPath) . "\" />"
        . FNCC_UI_Button($label, array("type" => "submit", "name" => "copied_action", "value" => $action, "variant" => $variant))
        . "</form> ";
};

FN_CopiedFilesRegister();
$files = FN_CopiedFilesFind();
$status = $readStatus($files);
$html = "";

//--------------------------- actions (POST only) ---------------------------->
$action = FN_GetParam("copied_action", $_POST, "html");
if ($action != "")
{
    $relPath = (string)FN_GetParam("copied_file", $_POST);
    $done = 0;
    $failed = 0;
    if (!hash_equals($token, (string)FN_GetParam("copied_token", $_POST)))
    {
        $html .= FNCC_UI_Alert(FN_Translate("invalid request, reload the page and try again"), "danger");
    }
    // Only paths found by the scan are accepted: the posted value never
    // builds a path by itself.
    elseif ($action == "update_outdated")
    {
        foreach ($status as $path => $state)
        {
            if ($state === "outdated")
            {
                FN_CopiedFileReplace($files[$path]['source'], $files[$path]['copy'], $path, false) ? $done++ : $failed++;
            }
        }
    }
    elseif (isset($files[$relPath], $status[$relPath]) && $status[$relPath] !== "current")
    {
        if ($action == "replace")
        {
            FN_CopiedFileReplace($files[$relPath]['source'], $files[$relPath]['copy'], $relPath, true) ? $done++ : $failed++;
        }
        elseif ($action == "keep")
        {
            // The copy stays as it is and counts as edited: the next change of
            // the FINIS file shows it again, as a conflict.
            FN_CopiedFilesSet(array($relPath => array("source" => sha1_file($files[$relPath]['source'])))) ? $done++ : $failed++;
        }
    }
    if ($done > 0)
    {
        FN_LogEvent("copied files: $action " . ($action == "update_outdated" ? "($done files)" : $relPath) . " by {$_FN['user']}", "update");
        $html .= FNCC_UI_Alert(FN_Translate("done") . ": $done", "success");
    }
    if ($failed > 0)
    {
        $html .= FNCC_UI_Alert(FN_Translate("files that could not be written") . ": $failed", "danger");
    }
    $status = $readStatus($files);
}

//--------------------------- page ---------------------------------------------->
if (realpath($_FN['src_finis']) === realpath($_FN['src_application']))
{
    echo $html . FNCC_UI_Alert(FN_Translate("the site runs inside the FINIS folder: no file is copied"));
    return;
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
    $buttons = $actionButton("replace", FN_Translate("replace with the FINIS file"), $relPath, $state === "outdated" ? "primary" : "");
    if ($state !== "customized")
    {
        $buttons .= $actionButton("keep", FN_Translate("keep the copy of the site"), $relPath);
    }
    $rows[] = array("<code>" . FNCC_UI_Escape($relPath) . "</code>", FNCC_UI_Escape($statusText[$state]), $buttons);
}
$toolbar = empty($counts['outdated']) ? "" : $actionButton("update_outdated", FN_Translate("update the outdated files") . " (" . $counts['outdated'] . ")", "", "primary");
$html .= FNCC_UI_Card(FN_Translate("files different from FINIS"), FNCC_UI_Table(array(FN_Translate("file"), FN_Translate("status"), ""), $rows, FN_Translate("every copy is equal to its FINIS file")), $toolbar);
echo $html;
