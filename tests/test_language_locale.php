<?php
require_once __DIR__.'/chatty.php';
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caPrepareLanguagePack','caBuildLanguageActions','caProcessLanguageTemplate']);
foreach ([[],['LanguagePack'=>null],['LanguagePack'=>'']] as $fields) {
 $template=$fields+['Language'=>true,'LanguageDefault'=>false];
 $actions=[['text'=>'Existing']];
 $language=[];
 $case='LanguagePack '.(array_key_exists('LanguagePack',$fields)?var_export($fields['LanguagePack'],true):'absent');
 CATest::mustEq("$case: Missing locale must skip language preparation", null, caPrepareLanguagePack($template,$language));
 CATest::mustEq("$case: Missing locale must preserve existing actions", $actions, caBuildLanguageActions($template,$fields['LanguagePack']??null,$actions));
 [$out,$result]=caProcessLanguageTemplate($template,$actions);
 CATest::mustEq("$case: Missing locale must leave the template alone", $template, $out);
 CATest::mustEq("$case: Missing locale must not produce invalid actions", $actions, $result);
}
echo "PASS: absent, null and empty language locales render without invalid actions\n";
