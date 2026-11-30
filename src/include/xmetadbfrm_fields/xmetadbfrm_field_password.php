<?php

//---------password--------------------------------------->
class xmetadbfrm_field_password
{

    function __construct()
    {
        
    }

    /**
     * Password input followed by a button that shows or hides the typed text.
     * Inline styles, inline SVG and an inline handler only: xmetadb fields must work
     * without external CSS or JS libraries, in any theme.
     *
     * @param string $attributes html attributes of the input, type excluded
     * @return string
     */
    static function input($attributes)
    {
        $label = function_exists("FN_Translate") ? FN_Translate("show password") : "show password";
        $label = htmlspecialchars($label, ENT_QUOTES);
        // previousSibling is the input: no whitespace between the two tags
        $toggle = "var i=this.previousSibling,s=i.type=='password';i.type=s?'text':'password';"
            . "this.setAttribute('aria-pressed',s);this.querySelector('line').style.display=s?'':'none';";
        return "<span style=\"display:flex;align-items:center;max-width:100%\">"
            . "<input $attributes type=\"password\" />"
            . "<button type=\"button\" title=\"$label\" aria-label=\"$label\" aria-pressed=\"false\" onclick=\"$toggle\""
            . " style=\"flex:none;min-width:44px;min-height:44px;margin-left:2px;padding:0 8px;border:1px solid #8888;border-radius:4px;background:transparent;color:inherit;cursor:pointer\">"
            . "<svg width=\"20\" height=\"20\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" aria-hidden=\"true\" style=\"display:block;margin:auto\">"
            . "<path d=\"M1 12s4-7 11-7 11 7 11 7-4 7-11 7S1 12 1 12z\"/><circle cx=\"12\" cy=\"12\" r=\"3\"/>"
            . "<line x1=\"3\" y1=\"21\" x2=\"21\" y2=\"3\" style=\"display:none\"/></svg>"
            . "</button></span>\n";
    }

    function show($params)
    {
        $attributes = isset($params["htmlattributes"]) ? $params["htmlattributes"] : "";
        $required = (isset($params['frm_required']) && $params['frm_required'] == 1 ) ? "required=\"required\"" : "";
        $toltips = ($params['frm_help'] != "") ? "title=\"" . $params['frm_help'] . "\"" : "";
        return self::input("$required autocomplete=\"off\" $attributes $toltips value=\"\" name=\"" . $params['name'] . "\"");
    }

    function view($params)
    {
        return "***";
    }

}

//---------password---------------------------------------<
