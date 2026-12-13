<?php
require_once __DIR__.'/load_functions.php';
caTestLoadFunctions('skins/Narrow/skin_helpers.php', ['caPrepareLanguagePack','caBuildLanguageActions','caProcessLanguageTemplate']);
foreach ([[],['LanguagePack'=>null],['LanguagePack'=>'']] as $fields) {
 $template=$fields+['Language'=>true,'LanguageDefault'=>false];
 $actions=[['text'=>'Existing']];
 $language=[];
 if (caPrepareLanguagePack($template,$language)!==null) throw new RuntimeException('Missing locale must skip language preparation');
 if (caBuildLanguageActions($template,$fields['LanguagePack']??null,$actions)!==$actions) throw new RuntimeException('Missing locale must preserve existing actions');
 [$out,$result]=caProcessLanguageTemplate($template,$actions);
 if ($out!==$template || $result!==$actions) throw new RuntimeException('Missing locale must not produce invalid actions');
}
echo "PASS: absent, null and empty language locales render without invalid actions\n";
