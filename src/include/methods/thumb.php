<?php
global $_FN;
ob_start();
$usecache=$_FN['use_cache'];
$usecache=false;
$filename=FN_GetParam("f",$_GET,"flat");
$maxh=FN_GetParam("h",$_GET,"flat");
$maxw=FN_GetParam("w",$_GET,"flat");
$table=FN_GetParam("t",$_GET,"flat");
$id=FN_GetParam("i",$_GET,"flat");
$d=FN_GetParam("d",$_GET,"flat");
$field=FN_GetParam("c",$_GET,"flat");
$forceratio=true;
$exists=true;
$format=FN_GetParam("format",$_GET,"flat");
if ($format!= "jpg")
{
    $format="png";
}
//-----------------------------protected files---------------------------------->
// With $_FN['xmetadb_file_access'] set, the application protects the files of
// its records:
//  - a thumbnail asked by table+id+field is served only to who may read that
//    record (the application decides, through the callback);
//  - a thumbnail asked by a raw path "f" may be any file EXCEPT one inside the
//    data folder, whose files have their own protected endpoint and must not
//    be reachable here. Other paths (the application's own images, external
//    documents) keep working as before.
if (!empty($_FN['xmetadb_file_access']) && is_callable($_FN['xmetadb_file_access']))
{
    if ($table!= "" || $id!= "" || $field!= "" || $d!= "")
    {
        // the record is looked up in the site's own database only
        $database=empty($_FN['database']) ? "fndatabase" : $_FN['database'];
        if ($d!= "" && $d!= $database)
        {
            http_response_code(403);
            die();
        }
        if ($table== "" || $id== "" || $field== "" || preg_match('/[^A-Za-z0-9_]/',$table.$field) || !call_user_func($_FN['xmetadb_file_access'],$table,$id,$field))
        {
            http_response_code(403);
            die();
        }
    }
    elseif ($filename!= "")
    {
        $real=realpath($filename);
        $datadir=realpath($_FN['datadir']);
        if ($real && $datadir && strpos($real,$datadir.DIRECTORY_SEPARATOR)=== 0)
        {
            http_response_code(403);
            die();
        }
    }
}
//-----------------------------protected files----------------------------------<
//-----------------------------files in xmetadb---------------------------------->
if ($d== "")
    $d="fndatabase";
if ($table!= "" && $id!= "" && $field!= "")
{
    // a table of the site database through FN_XMDBTable(), with its driver and
    // connection (a bare XMETATable reads it with the default driver and does
    // not find the records of a MySQL site); another database folder as before
    $database=empty($_FN['database']) ? "fndatabase" : $_FN['database'];
    if ($d== $database && preg_match('/^[A-Za-z0-9_]+$/',$table) && file_exists("{$_FN['datadir']}/$database/$table.php"))
        $tb=FN_XMDBTable($table);
    else
        $tb=new XMETATable("$d",$table,$_FN['datadir']);
    // the file on disk: get_file() is its web address, which an application
    // may point to its own endpoint ($_FN['xmetadb_file_url'])
    $filename=$tb->getFilePath(array("{$tb->primarykey}"=>$id),"$field");
}
//-----------------------------files in xmetadb----------------------------------<
//---------------fix max and min----------------------------------------------->
if ($maxh== "" && $maxw== "")
{
    $maxh=32;
    $maxw=32;
}
if ($maxh== "" && $maxw!= "")
{
    $maxh=$maxw;
}
if ($maxw== "" && $maxh!= "")
{
    $maxw=$maxh;
}
//---------------fix max and min-----------------------------------------------<
//---------------fix filename   ----------------------------------------------->
// missing file: the generic image icon (the copy in the site, or the one of finis)
$fallback = file_exists("images/mime/image.png") ? "images/mime/image.png" : "{$_FN['src_finis']}/images/mime/image.png";
if ($filename== "" || !file_exists($filename))
{
    $filename=$fallback;
    $exists=false;
}
//---------------fix filename   -----------------------------------------------<
//-----------------------------cache------------------------------------------->
$thumbcachefile="{$_FN['datadir']}/_THUMBS/{$maxw}x{$maxh}_".md5($filename).".".filemtime($filename).".$format";
if ($forceratio)
    $thumbcachefile="{$_FN['datadir']}/_THUMBS/{$maxw}x{$maxh}_ratio_".md5($filename).".".filemtime($filename).".$format";

if ($usecache && $exists && file_exists("$thumbcachefile"))
{
    header("Location:".$thumbcachefile);
    die();
}
//-----------------------------cache-------------------------------------------<
//----------------------------read file---------------------------------------->
list($width,$height,$type,$attr)=getimagesize($filename);
if (!$width)
{
    $filename=$fallback;
    $exists=false;
    list($width,$height,$type,$attr)=getimagesize($filename);
}
// rotated photos: width and height are swapped
$orientation=thumb_exif_orientation($filename);
if ($orientation== 6 || $orientation== 8)
{
    $tmp=$height;
    $height=$width;
    $width=$tmp;
}
//----------------------------read file----------------------------------------<
//----------------------------new size ---------------------------------------->
$new_height=$height;
if ($maxw!= "" && $width>= $maxw)
{
    $new_width=$maxw;
    $new_height=$height * ($new_width / $width);
}
//se troppo alta
if ($maxh!= "" && $new_height>= $maxh)
{
    $new_height=$maxh;
    $new_width=$width * ($new_height / $height);
}
// se l' immagine e gia piccola
if ($maxw!= "" && $maxh!= "" && $width<= $maxw && $height<= $maxh)
{
    $new_width=$width;
    $new_height=$height;
}
//----------------------------new size ----------------------------------------<
//----------------------------load image resource------------------------------>
switch($type)
{
    case 1 :
        $source=ImageCreateFromGif($filename);
        break;
    case 2 :
        $source=ImageCreateFromJpeg($filename);
        break;
    case 3 :
        $source=ImageCreateFromPng($filename);
        break;
    default :
        $tmb=null;
        $size[0]=$size[1]=150;
        $source=ImageCreateTrueColor(150,150);
        $rosso=ImageColorAllocate($source,255,0,0);
        ImageString($source,5,10,10,"Not a valid",$rosso);
        ImageString($source,5,10,30,"GIF, JPEG or PNG",$rosso);
        ImageString($source,5,10,50,"image.",$rosso);
}
image_fix_orientation($source,$filename);
//----------------------------load image resource------------------------------<
//----------------------------create thumb resource---------------------------->
$thumb=imagecreatetruecolor($maxw,$maxh);
$thumb_h=$maxh;
$thumb_w=$maxw;
$white=imagecolorallocate($thumb,255,255,255);
$black=imagecolorallocate($thumb,0,0,0);
imagecolortransparent($thumb,$white);
imagefilledrectangle($thumb,0,0,$thumb_w,$thumb_h,$white);
//----------------------------create thumb resource----------------------------<
//-------------------------------   center image         ---------------------->
$sx=0;
$sy=0;
if ($thumb_h > $new_height)
{
    $sy=round(($thumb_h - $new_height) / 2);
}
if ($thumb_w > $new_width)
{
    $sx=round(($thumb_w - $new_width) / 2);
}
//-------------------------------   center image         ----------------------<
//---------------------------------resize-------------------------------------->
imagecopyresampled($thumb,$source,$sx,$sy,0,0,$new_width,$new_height,$width,$height);
//---------------------------------resize--------------------------------------<
// Output
$fname="imagejpeg";
if ($format== "png")
{
    $fname="imagepng";
}
if ($usecache)
{
    if (!file_exists($thumbcachefile))
    {
        if (!file_exists("{$_FN['datadir']}/_THUMBS/"))
            mkdir("{$_FN['datadir']}/_THUMBS/");
    }
    $fname($thumb,$thumbcachefile);
    if (PHP_VERSION_ID < 80000) imagedestroy($thumb);
    ob_get_clean();
    header("Location:".$thumbcachefile);
}
else
{
    while(false!== ob_get_clean()
    );
    if ($format== "png")
    {
        header("Content-type: image/png");
    }
    else
    {
        header("Content-type: image/jpeg");
    }
    $fname($thumb);
    if (PHP_VERSION_ID < 80000) imagedestroy($thumb);
}
/**
 * EXIF orientation of an image, 0 when unknown.
 * exif_read_data() reads only JPEG and TIFF files and warns on any other
 * format (PNG, GIF, the default.png placeholder), so other files are skipped.
 *
 * @param string $filename
 * @return int
 */
function thumb_exif_orientation($filename)
{
    if (!function_exists("exif_read_data"))
        return 0;
    $info=@getimagesize($filename);
    if (empty($info[2]) || !in_array($info[2],array(IMAGETYPE_JPEG,IMAGETYPE_TIFF_II,IMAGETYPE_TIFF_MM)))
        return 0;
    $exif=@exif_read_data($filename);
    if (!is_array($exif) || empty($exif['Orientation']))
        return 0;
    return intval($exif['Orientation']);
}
/**
 * 
 * @param type $image
 * @param type $filename
 */
function image_fix_orientation(&$image,$filename)
{
    if (function_exists("exif_read_data"))
    {
        $orientation=thumb_exif_orientation($filename);
        if ($orientation)
        {
            switch($orientation)
            {
                default:
                    break;
                case 3:
                    $image=imagerotate($image,180,0);
                    break;

                case 6:
                    $image=imagerotate($image,-90,0);
                    break;

                case 8:
                    $image=imagerotate($image,90,0);
                    break;
            }
        }
    }
    else
    {
        
    }
}
