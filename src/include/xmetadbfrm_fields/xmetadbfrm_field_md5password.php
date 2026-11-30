<?php

require_once __DIR__ . "/xmetadbfrm_field_password.php";

//---------password--------------------------------------->
class xmetadbfrm_field_md5password
{

    function show($params)
    {
        $toltips=($params['frm_help']!= "") ? "title=\"".$params['frm_help']."\"" : "";
        return xmetadbfrm_field_password::input("$toltips value=\"\" autocomplete=\"off\" name=\"".$params['name']."\"");
    }

    function formtovalue($str)
    {
        return md5($str);
    }

}

