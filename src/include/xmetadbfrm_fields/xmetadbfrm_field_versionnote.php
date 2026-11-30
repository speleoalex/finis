<?php

require_once __DIR__ . "/xmetadbfrm_field_varchar.php";

/**
 * Note of the version of a record (frm_type versionnote): it describes one save, so the
 * form shows the note stored with the current version as text and an empty input for the
 * note of the save about to be made. Saving with the input empty stores an empty note: an
 * old note is never carried over to a version it does not describe.
 * The posted value stays in the input when it differs from the stored one (a form shown
 * again after a validation error, the pending proposal of the user).
 */
class xmetadbfrm_field_versionnote extends xmetadbfrm_field_varchar
{

    function show($params)
    {
        $stored = "";
        if (!empty($params['is_update']) && isset($params['fieldform'], $params['oldvalues_primarikey']) && is_object($params['fieldform'])) {
            $pk = isset($params['oldvalues'][$params['oldvalues_primarikey']]) ? $params['oldvalues'][$params['oldvalues_primarikey']] : "";
            $row = $pk !== "" ? $params['fieldform']->xmltable->GetRecordByPrimaryKey($pk) : false;
            // the form passes its values with "{" escaped: compare and print the same way
            if (is_array($row) && isset($row[$params['realname']]))
                $stored = (string) $params['fieldform']->EncodeValue((string) $row[$params['realname']]);
        }
        if (str_replace("\r\n", "\n", (string) $params['value']) === str_replace("\r\n", "\n", $stored))
            $params['value'] = "";
        $html = "";
        if ($stored !== "") {
            $label = function_exists("FN_Translate") ? FN_Translate("note of the current version") : "note of the current version";
            $html .= "<div class=\"form-text\">" . htmlspecialchars($label) . ": " . htmlspecialchars($stored) . "</div>";
        }
        return $html . parent::show($params);
    }

}
