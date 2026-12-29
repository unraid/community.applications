<?php
/* Templates are XML files. CA reads them into lists and writes the XML that dockerMan installs. */
require_once __DIR__ . "/sandbox.php";

$file = boxFile("/boot/template.xml",'<?xml version="1.0"?>
<Container version="2">
  <Name>Plex</Name>
  <Repository>lscr.io/linuxserver/plex</Repository>
  <Network>bridge</Network>
  <Overview>Streams &lt;b&gt;movies&lt;/b&gt; &amp; music</Overview>
  <Config Name="Web" Target="32400" Default="32400" Type="Port">8080</Config>
  <Config Name="Data" Target="/config" Default="/mnt/user/appdata/plex" Type="Path"/>
</Container>');
$app = readXmlFile($file);
eq("readXmlFile: name and image",["Plex","lscr.io/linuxserver/plex"],[$app['Name'],$app['Repository']]);
eq("readXmlFile: what CA adds",["linuxserver","linuxserver","Plex","plex",$file],[$app['Author'],$app['SortAuthor'],$app['SortName'],$app['DockerHubName'],$app['Path']]);
eq("readXmlFile: the first setting",["@attributes"=>["Name"=>"Web","Target"=>"32400","Default"=>"32400","Type"=>"Port"],"value"=>"8080"],$app['Config'][0]);
eq("readXmlFile: a setting without a value","",$app['Config'][1]['value']);
ok("readXmlFile: missing fields are null",array_key_exists("Requires",$app) && $app['Requires'] === null);
eq("readXmlFile: it counts the containers",1,$statistics['docker']);
ok("readXmlFile: the generic way adds nothing of its own",! isset(readXmlFile($file,true)['SortAuthor']));

$file = boxFile("/boot/one.xml",'<Container><Name>One</Name><Repository>a/b</Repository><Config Name="Web" Type="Port">80</Config></Container>');
$app = readXmlFile($file);
eq("readXmlFile: one setting has the format of the feed",["@attributes"=>["Name"=>"Web","Type"=>"Port"],"value"=>"80"],$app['Config']);

$file = boxFile("/boot/plugin.xml",'<Container><Name>My Plugin</Name><Plugin>true</Plugin><PluginURL>https://x/my.plg</PluginURL><PluginAuthor>Bob</PluginAuthor></Container>');
$app = readXmlFile($file);
eq("readXmlFile: a plugin",["Bob","https://x/my.plg","Bob"],[$app['Author'],$app['Repository'],$app['SortAuthor']]);

eq("readXmlFile: broken XML",false,readXmlFile(boxFile("/boot/bad.xml","<Container><Name>x</Container>")));
eq("readXmlFile: an empty file",false,readXmlFile(boxFile("/boot/empty.xml","")));
eq("readXmlFile: a file that does not exist",false,readXmlFile(box("/boot/none.xml")));
eq("readXmlFile: no name",false,readXmlFile(""));
noWarnings("readXmlFile gives no PHP warnings");

// makeXML writes a template that reads back the same.
$template = [
	"Name"        => "Tom & Jerry's <App>",
	"Repository"  => "someone/app:latest",
	"Network"     => "bridge",
	"Overview"    => "A \"good\" app & more",
	"Description" => "old text",
	"Config"      => [
		["@attributes"=>["Name"=>"Web","Type"=>"Port"],"value"=>"80"],
		["@attributes"=>["Name"=>"Key","Type"=>"Variable"],"value"=>"a&b<c>"],
		["@attributes"=>["Name"=>"Empty","Type"=>"Variable"]],
	],
];
$xml = simplexml_load_string(makeXML($template));
ok("makeXML: it is valid XML",$xml !== false);
eq("makeXML: special characters are kept",[$template['Name'],$template['Overview']],[(string)$xml->Name,(string)$xml->Overview]);
eq("makeXML: the description is the overview",$template['Overview'],(string)$xml->Description);
eq("makeXML: settings make it version 2","2",(string)$xml['version']);
eq("makeXML: all settings are there",["Web","Key","Empty"],array_map(fn($c) => (string)$c['Name'],iterator_to_array($xml->Config,false)));
eq("makeXML: their values",["80","a&b<c>",""],array_map("strval",iterator_to_array($xml->Config,false)));
$xml = simplexml_load_string(makeXML(["Name"=>"v1","Overview"=>""]));
ok("makeXML: an old template without settings has no version",! isset($xml['version']));
$xml = simplexml_load_string(makeXML(["Name"=>"one","Overview"=>"","Config"=>["@attributes"=>["Name"=>"Web"],"value"=>"80"]]));
eq("makeXML: a single setting",["Web","80"],[(string)$xml->Config['Name'],(string)$xml->Config]);
noWarnings("makeXML gives no PHP warnings");

$app = ["Config"=>["@attributes"=>["Name"=>"Web"],"value"=>"80"],"Network"=>"bridge"];
fixAttributes($app,"Config");
fixAttributes($app,"Network");
fixAttributes($app,"Missing");
eq("fixAttributes: one setting becomes a list of one, text stays text",["Config"=>[["@attributes"=>["Name"=>"Web"],"@value"=>"80"]],"Network"=>"bridge"],$app);

// Markup is removed from templates, but text with angles is not markup.
$app = ["Name"=>"<b>Plex</b>","Requires"=>"line 1&lt;br&gt;line 2","Overview"=>"needs &lt;50 MB","Config"=>[["@attributes"=>["Description"=>"<script>alert(1)</script>"]]],"Icon"=>"https://x/i.png?a=1&amp;b=2"];
removeXMLtags($app);
ok("removeXMLtags: no tags are left in the name",! str_contains($app['Name'],"<"));
ok("removeXMLtags: also not in the settings",! preg_match('/[<>]/',$app['Config'][0]['@attributes']['Description']));
eq("removeXMLtags: a description stays as it is","needs &lt;50 MB",$app['Overview']);
eq("removeXMLtags: text without tags stays as it is","https://x/i.png?a=1&amp;b=2",$app['Icon']);

// Array2XML
$xml = Array2XML::createXML("root",["yes"=>true,"no"=>false,"item"=>["a","b"],"html"=>["@cdata"=>"<b>"],"with"=>["@attributes"=>["id"=>"1"],"@value"=>"text"]])->saveXML();
foreach (["<yes>true</yes>","<no>false</no>","<item>a</item>","<item>b</item>","<html><![CDATA[<b>]]></html>",'<with id="1">text</with>'] as $part) ok("Array2XML writes $part",str_contains($xml,$part));
foreach (["a tag"=>["bad tag"=>1],"an attribute"=>["ok"=>["@attributes"=>["bad name"=>1]]]] as $what => $list) {
	try {
		Array2XML::createXML("root",$list);
		ok("Array2XML refuses a space in the name of $what",false);
	} catch (Exception $e) {
		ok("Array2XML refuses a space in the name of $what",stripos($e->getMessage(),"character") !== false,$e->getMessage());
	}
}

// TypeConverter
foreach (["array"=>[1],"object"=>new stdClass,"json"=>'{"a":1}',"serialized"=>serialize(["a"]),"xml"=>"<a><b>1</b></a>","other"=>"plain text"] as $type => $value) eq("TypeConverter recognizes $type",$type,TypeConverter::is($value));
foreach (["JSON"=>'{"a":"1"}',"serialized"=>serialize(["a"=>"1"]),"XML"=>"<x><a>1</a></x>","an object"=>(object)["a"=>"1"]] as $type => $value) eq("TypeConverter makes a list of $type",["a"=>"1"],TypeConverter::toArray($value));
eq("TypeConverter: tags with the same name become a list",["a"=>["1","2"]],TypeConverter::xmlToArray("<x><a>1</a><a>2</a></x>"));
eq("TypeConverter: not XML",false,TypeConverter::xmlToArray("not xml"));
noWarnings("no other PHP warnings");

// Requires: the marks around a name that CA can search for
$requires = fn($text) => (string)simplexml_load_string(makeXML(["Name"=>"x","Overview"=>"","Requires"=>$text]))->Requires;
eq("the marks are removed","Requires a Postgres database and Nginx Proxy Manager.",$requires('Requires a //Postgres\\\\ database and //Nginx Proxy Manager\\\\.'));
eq("a web address before it stays","See https://x.com/a and Redis",$requires('See https://x.com/a and //Redis\\\\'));
eq("text without marks stays","See https://x.com // C:\\dir",$requires('See https://x.com // C:\\dir'));

suite_done();
