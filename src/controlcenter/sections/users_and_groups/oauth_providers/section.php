<?php

/**
 * OAuth providers: the external services the users log in with
 * (fn_oauth_providers, used by FN_ManageLoginWithOpenAuthentication()).
 *
 * A preset creates a disabled record with the addresses and the scope of a
 * known provider and opens it: the edit form shows the redirect URI to register
 * with the provider (it contains the id of the record, known only after the
 * insert), the administrator pastes client ID and secret and enables it.
 *
 * @package Finis_controlcenter
 * @author Alessandro Vernassa <speleoalex@gmail.com>
 * @license http://opensource.org/licenses/gpl-license.php GNU General Public License
 */
defined('_FNEXEC') or die('Restricted access');
global $_FN;
if (!FN_IsAdmin())
{
    echo FNCC_UI_Alert(FN_Translate("operation is not permitted"), "danger");
    return;
}
FN_InitTables();
$opt = FN_GetParam("opt", $_GET, "html");
$tablename = "fn_oauth_providers";
$postgetkey = "__xdb_$tablename";
$token = hash_hmac("sha256", "oauth_providers|" . $_FN['user'], FN_GetSiteSecret());

// The login reads the email address from userinfo_url: every preset must give one.
// Microsoft: "consumers" accepts only personal accounts, whose address is
// verified; with "common" any Entra tenant could claim any address.
$presets = array(
    "google" => array(
        "name" => "Google",
        "auth_url" => "https://accounts.google.com/o/oauth2/v2/auth",
        "token_url" => "https://oauth2.googleapis.com/token",
        "userinfo_url" => "https://openidconnect.googleapis.com/v1/userinfo",
        "scope" => "openid email profile",
        "console" => "https://console.cloud.google.com/auth/clients",
    ),
    "microsoft" => array(
        "name" => "Microsoft",
        "auth_url" => "https://login.microsoftonline.com/consumers/oauth2/v2.0/authorize",
        "token_url" => "https://login.microsoftonline.com/consumers/oauth2/v2.0/token",
        "userinfo_url" => "https://graph.microsoft.com/oidc/userinfo",
        "scope" => "openid email profile",
        "console" => "https://entra.microsoft.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade",
    ),
    "facebook" => array(
        "name" => "Facebook",
        "auth_url" => "https://www.facebook.com/dialog/oauth",
        "token_url" => "https://graph.facebook.com/oauth/access_token",
        "userinfo_url" => "https://graph.facebook.com/me?fields=id,name,email,picture",
        "scope" => "email public_profile",
        "console" => "https://developers.facebook.com/apps",
    ),
    "github" => array(
        "name" => "GitHub",
        "auth_url" => "https://github.com/login/oauth/authorize",
        "token_url" => "https://github.com/login/oauth/access_token",
        "userinfo_url" => "https://api.github.com/user",
        "scope" => "read:user user:email",
        "console" => "https://github.com/settings/developers",
    ),
    "linkedin" => array(
        "name" => "LinkedIn",
        "auth_url" => "https://www.linkedin.com/oauth/v2/authorization",
        "token_url" => "https://www.linkedin.com/oauth/v2/accessToken",
        "userinfo_url" => "https://api.linkedin.com/v2/userinfo",
        "scope" => "openid profile email",
        "console" => "https://www.linkedin.com/developers/apps",
    ),
);
$editLink = function ($id) use ($opt, $postgetkey)
{
    return "?fnapp=controlcenter&opt=" . urlencode($opt) . "&op_$postgetkey=insnew&pk_$postgetkey=" . urlencode($id);
};
$table = FN_XMDBTable($tablename);

//--------------------------- new provider from a preset (POST only) --------->
$presetKey = FN_GetParam("oauth_preset", $_POST, "html");
if ($presetKey != "")
{
    if (!hash_equals($token, (string) FN_GetParam("oauth_token", $_POST)) || !isset($presets[$presetKey]))
    {
        echo FNCC_UI_Alert(FN_Translate("invalid request, reload the page and try again"), "danger");
    }
    else
    {
        $values = $presets[$presetKey];
        unset($values['console']);
        $values['enabled'] = 0;
        $record = $table->InsertRecord($values);
        if (is_array($record) && !empty($record['id']))
        {
            FN_LogEvent("OAuth provider {$values['name']} ({$record['id']}) added by {$_FN['user']}", "oauth");
            FN_Redirect($editLink($record['id']));
        }
        echo FNCC_UI_Alert(FN_Translate("error"), "danger");
    }
}
//--------------------------- new provider from a preset (POST only) ---------<

if (!function_exists("curl_init"))
{
    echo FNCC_UI_Alert(FN_Translate("the PHP extension curl is missing: the login with the providers does not work"), "danger");
}

$op = FN_GetParam("op_$postgetkey", $_GET, "html");
$pk = FN_GetParam("pk_$postgetkey", $_GET, "html");
//the editor shows the form again after a save, so the box stays
$record = ($op == "insnew" && $pk != "") ? $table->GetRecordByPk($pk) : null;
if (is_array($record))
{
    //------------------------- provider side of the record being edited ---->
    $preset = null;
    $host = isset($record['auth_url']) ? parse_url((string) $record['auth_url'], PHP_URL_HOST) : "";
    foreach ($presets as $item)
    {
        if ($host && $host == parse_url($item['auth_url'], PHP_URL_HOST))
        {
            $preset = $item;
        }
    }
    $redirectUri = FN_OAuthRedirectUri($record['id']);
    $body = "<p>" . FNCC_UI_Escape(FN_Translate("register this address with the provider as redirect URI (callback URL)")) . ":</p>";
    $body .= "<p><input type=\"text\" class=\"form-control\" aria-label=\"redirect URI\" readonly=\"readonly\" value=\"" . FNCC_UI_Escape($redirectUri) . "\" /></p>";
    $body .= "<ol>";
    if ($preset)
    {
        $body .= "<li>" . FNCC_UI_Escape(FN_Translate("create the application in the console of the provider")) . ": <a href=\"" . FNCC_UI_Escape($preset['console']) . "\" target=\"_blank\" rel=\"noopener\">" . FNCC_UI_Escape($preset['console']) . "</a></li>";
    }
    else
    {
        $body .= "<li>" . FNCC_UI_Escape(FN_Translate("create the application in the console of the provider and fill in the addresses and the scope given by its documentation")) . "</li>";
    }
    $body .= "<li>" . FNCC_UI_Escape(FN_Translate("copy client ID and client secret into the form below, tick enabled and save")) . "</li>";
    $body .= "<li>" . FNCC_UI_Escape(FN_Translate("step by step instructions for each provider: how this page works, at the top of the page")) . "</li>";
    $body .= "</ol>";
    echo FNCC_UI_Card(FN_Translate("settings at the provider") . ($preset ? ": {$preset['name']}" : ""), $body);
    //------------------------- provider side of the record being edited ----<
}
elseif ($op == "")
{
    //------------------------- presets and checks of the list -------------->
    $buttons = array();
    foreach ($presets as $key => $item)
    {
        $buttons[] = FNCC_UI_Button($item['name'], array("type" => "submit", "name" => "oauth_preset", "value" => $key));
    }
    $buttons[] = FNCC_UI_Button(FN_Translate("other provider"), array("href" => "?fnapp=controlcenter&opt=" . urlencode($opt) . "&op_$postgetkey=insnew", "variant" => "quiet"));
    $body = "<p>" . FNCC_UI_Escape(FN_Translate("choose the provider: it is added disabled with its addresses, then its page shows what to register with the provider")) . "</p>";
    $body .= "<form method=\"post\" action=\"?fnapp=controlcenter&amp;opt=" . FNCC_UI_Escape(urlencode($opt)) . "\">"
        . "<input type=\"hidden\" name=\"oauth_token\" value=\"" . FNCC_UI_Escape($token) . "\" />"
        . FNCC_UI_Toolbar($buttons) . "</form>";
    echo FNCC_UI_Card(FN_Translate("add a provider"), $body);

    $incomplete = array();
    $records = $table->GetRecords(array("enabled" => 1));
    foreach (is_array($records) ? $records : array() as $item)
    {
        if (trim((string) $item['client_id']) == "" || trim((string) $item['client_secret']) == "")
        {
            $incomplete[] = $item['name'];
        }
    }
    if ($incomplete)
    {
        echo FNCC_UI_Alert(FN_Translate("enabled without client ID or client secret, the login does not work") . ": " . implode(", ", $incomplete), "warning");
    }
    //------------------------- presets and checks of the list --------------<
}

FNCC_XMETATableEditor($tablename, array("fields" => "avatar|name|enabled"));
