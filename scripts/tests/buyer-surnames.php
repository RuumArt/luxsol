<?php
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__, 2) . '/www/local/php_interface/room/classes/Tools/BuyerSurnameSync.php';
use Room\Tools\BuyerSurnameSync as Sync;
$checks = 0;
function check($name, $value) { global $checks; if (!$value) { throw new RuntimeException($name); } $checks++; echo "PASS: $name\n"; }
$user = ['NAME'=>'Robert', 'LAST_NAME'=>''];
$payers = [['ORDER_ID'=>2871,'PAYER_NAME'=>'Robert','PAYER_LAST_NAME'=>'Herda']];
check('surname present only in order becomes a profile candidate', Sync::decide($user,$payers)['surname'] === 'Herda');
check('filled surname is preserved', Sync::decide(array_replace($user,['LAST_NAME'=>'Existing']),$payers)['reason'] === 'already_filled');
check('administrator profile is protected', Sync::decide($user+['IS_ADMIN'=>true],$payers)['reason'] === 'protected_profile');
check('external identity is protected', Sync::decide($user+['EXTERNAL_AUTH_ID'=>'ldap'],$payers)['reason'] === 'protected_profile');
check('another payer does not overwrite the buyer identity', Sync::decide($user,[['ORDER_ID'=>1,'PAYER_NAME'=>'Peter','PAYER_LAST_NAME'=>'Herda']])['reason'] === 'first_name_mismatch');
check('multiple surnames need manual review', Sync::decide($user,array_merge($payers,[['ORDER_ID'=>2,'PAYER_NAME'=>'Robert','PAYER_LAST_NAME'=>'Other']]))['reason'] === 'conflicting_surnames');
check('all payer first names must match', Sync::decide($user,array_merge($payers,[['ORDER_ID'=>2,'PAYER_NAME'=>'Peter','PAYER_LAST_NAME'=>'Herda']]))['reason'] === 'first_name_mismatch');
check('delivery recipient surname is ignored', Sync::decide($user,[['ORDER_ID'=>1,'LAST_NAME_2'=>'Herda','FIO_2'=>'Robert']])['reason'] === 'missing_order_surname');
check('case and extra spaces preserve Slovak characters', Sync::decide(['NAME'=>' Pavol ','LAST_NAME'=>''],[['ORDER_ID'=>1,'PAYER_NAME'=>'pavol','PAYER_LAST_NAME'=>' Chorvát ']])['surname'] === 'Chorvát');
check('unreasonable surname length is rejected', Sync::decide($user,[['ORDER_ID'=>1,'PAYER_NAME'=>'Robert','PAYER_LAST_NAME'=>str_repeat('a',51)]])['reason'] === 'invalid_surname');
check('numeric test data is not a surname', Sync::decide($user,[['ORDER_ID'=>1,'PAYER_NAME'=>'Robert','PAYER_LAST_NAME'=>'12345']])['reason'] === 'invalid_surname');
echo "$checks checks passed. No database or message operations.\n";
