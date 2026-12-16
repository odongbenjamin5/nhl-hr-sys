<?php
require_once __DIR__.'/../../config/config.php';require_once __DIR__.'/../../config/database.php';require_once __DIR__.'/../../includes/auth.php';require_once __DIR__.'/../../includes/functions.php';require_once __DIR__.'/../../includes/hr_modules.php';
start_session();hr_require_disciplinary_access();$id=(int)query('id',0);
$attachment=db_fetch_one("SELECT * FROM disciplinary_case_attachments WHERE id=?",[$id]);if(!$attachment){http_response_code(404);exit;}
$path=hr_secure_file_path($attachment['file_path']);$mime=hr_file_mime($attachment['file_path']);$allowed=['application/pdf','image/jpeg','image/png','application/msword','application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
if(!$path||!$mime||!in_array($mime,$allowed,true)){http_response_code(404);exit;}
header('Content-Type: '.$mime);header('Content-Length: '.(string)filesize($path));header('Content-Disposition: attachment; filename="'.preg_replace('/[^A-Za-z0-9_.-]+/','_',$attachment['original_file_name']).'"');header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');readfile($path);
