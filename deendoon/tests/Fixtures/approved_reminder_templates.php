<?php

/**
 * The 11 reminder bodies approved by the project owner, kept here verbatim as an INDEPENDENT copy
 * of what MessageTemplateService must provision (a test compares the two byte for byte).
 * Do not "fix" wording here: a change to an approved message needs the owner's approval first.
 */
return [
    'Fourth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaan rajaynaynaa inaad caafimaad qabto.

Waxaan ku xusuusinaynaa in lagugu leeyahay deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.

Waxaan qiimaynaynaa macaamilnimada iyo wada shaqaynta naga dhexeysa, waxaana si xushmad leh kaaga codsanaynaa inaad bixiso deyntaada si xiriirkeenna ganacsi u sii ahaado mid wanaagsan.

Mahadsanid,
{company_name}
BODY,
    'Fifth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaan ku xusuusinaynaa in la gaaray waqtigii lacag-bixinta deyntaada oo dhan {amount_due}, taas oo ku beegan {due_date}.

Waxaan kaa codsanaynaa inaad bixiso lacagta kugu waajibka ah, ama aad nala soo xiriirto haddii aad u baahan tahay faahfaahin dheeraad ah oo ku saabsan lacagta lagugu leeyahay.

Mahadsanid,
{company_name}
BODY,
    'Sixth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaa weli kugu taagan deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.

Deyntu waa masuuliyad u baahan in laga dhabeeyo. Waxaan kaa codsanaynaa inaadan dib u dhigin bixinteeda, isla markaana aad ilaaliso xuquuqda shirkadda iyo waajibaadka macaamilnimo.

Fadlan qaado tallaabo aad ku bixinayso deyntaada.

Mahadsanid,
{company_name}
BODY,
    'Seventh Reminder' => <<<'BODY'
Walaal {customer_name},

Inkasta oo aan hore kuula soo xiriirnay, haddana weli waxaa kugu taagan deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.

Ilaa hadda ma aanan helin jawaab ama qorshe cad oo ku saabsan bixinta deyntan.

Waxaan kaa codsanaynaa inaad arrintan si dhab ah u qaadato. Fadlan nala soo xiriir oo noo caddee goorta aad bixinayso deynta.

Mahadsanid,
{company_name}
BODY,
    'Eighth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaa kugu taagan deyn dhan {amount_due}, taas oo waqtigii bixinteedu ahaa {due_date}.

Haddii ay jiraan duruufo dhaqaale ama caqabado kaa hor istaagaya bixinta deynta, waxaan diyaar u nahay inaan kula hadalno oo aan xal macquul ah ka gaarno.

Waxaan kaa codsanaynaa inaad nala wadaagto xaaladdaada, si aan uga wada shaqayno xalinta arrintan.

Mahadsanid,
{company_name}
BODY,
    'Ninth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaa weli lagugu leeyahay deyn dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.

Haddii aadan awoodin inaad deynta oo dhan hal mar bixiso, waxaad bilaabi kartaa inaad qayb-qayb u bixiso.

Lacag yar oo joogto ah ayaa ka wanaagsan ballanqaad aan ficil lahayn. Fadlan nala soo wadaag qorshahaaga bixineed si aan heshiis cad uga gaarno.

Mahadsanid,
{company_name}
BODY,
    'Tenth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaan ku wargelinaynaa in deynta kugu taagan oo dhan {amount_due} ay muddo soo daahday, iyadoo waqtigii bixintu ahaa {due_date}.

Inkastoo aan hore kuu soo xusuusinay, haddana weli xal kama gaarin bixinta deyntan.

Haddii aadan bixin deynta ama nala soo wadaagin qorshe rasmi ah oo bixineed, waxaa dhici karta in shirkaddu qaaddo tallaabooyin dheeraad ah oo lagu soo ceshanayo xuquuqdeeda.

Fadlan arrintan si degdeg ah uga jawaab.

Mahadsanid,
{company_name}
BODY,
    'Eleventh Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaan ku ogeysiinaynaa in deynta kugu taagan oo dhan {amount_due}, oo waqtigii bixinteedu ahaa {due_date}, aan weli la bixin.

Haddii aan deynta lagu bixin muddada laguu qabtay ama aan nala soo gaarin qorshe rasmi ah oo bixineed, shirkaddu waxay tixgelin kartaa inay kiiska u gudbiso hay'adaha sharciga ee awoodda u leh, iyadoo la raacayo habraacyada sharciga.

Waxaan weli ku siinaynaa fursad aad arrintan ku xalliso adigoo si toos ah nala soo xiriiraya.

Mahadsanid,
{company_name}
BODY,
    'Twelfth Reminder' => <<<'BODY'
Walaal {customer_name},

Deynta kugu taagan oo dhan {amount_due} weli lama bixin, inkastoo waqtigii bixinteedu ahaa {due_date}.

Waxaan marar badan isku daynay inaan kula soo xiriirno si aan arrintan xal uga gaarno, balse weli ma helin jawaab cad.

Waxaan kaa codsanaynaa inaad nala soo xiriirto ka hor inta aan la qaadin tallaabooyin kale oo ku saabsan soo celinta deynta.

Mahadsanid,
{company_name}
BODY,
    'Thirteenth Reminder' => <<<'BODY'
Walaal {customer_name},

Waxaan ku xusuusinaynaa in deyn dhan {amount_due} ay weli kugu maqan tahay, taas oo waqtigii bixinteedu ahaa {due_date}.

Bixinta deynta iyo ilaalinta heshiiska macaamilnimo waa waajib. Haddii deynta aan lagu bixin muddada laguu qabtay, shirkaddu waxay dib u qiimeyn kartaa sii wadidda adeegga iyo heshiiska, waxaana dhici karta in adeegga la hakiyo ama heshiiska la soo afjaro, iyadoo la raacayo heshiiska iyo habraacyada khuseeya.

Fadlan nala soo xiriir si arrintan looga gaaro xal ka hor inta aysan heerkaas gaarin.

Mahadsanid,
{company_name}
BODY,
    'Fourteenth Reminder' => <<<'BODY'
Walaal {customer_name},

Tani waa ogeysiiska ugu dambeeya ee ku saabsan deynta kugu maqan oo dhan {amount_due}, taas oo lagaa rabay inaad bixiso ugu dambayn {due_date}.

Inkasta oo shirkaddu ku siisay waqti iyo fursado badan oo aad ku bixin karto, haddana weli ma jirto xal cad.

Haddii aadan deynta ku bixin muddada kama dambaysta ah ee laguu qabtay ama aadan nala soo xiriirin si aad u soo gudbiso qorshe bixineed, shirkaddu waxay bilaabi kartaa habraacyada rasmiga ah ee soo celinta deynta, oo ay ku jiraan tallaabo sharciyeed.

Fadlan arrintan si degdeg ah uga jawaab.

Mahadsanid,
{company_name}
BODY,
];
