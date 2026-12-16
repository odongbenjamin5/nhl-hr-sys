<?php
require_once __DIR__.'/../../config/config.php';require_once __DIR__.'/../../config/database.php';require_once __DIR__.'/../../includes/auth.php';require_once __DIR__.'/../../includes/functions.php';require_once __DIR__.'/../../includes/hr_modules.php';
start_session();require_login();$id=(int)query('id',0);
$assignment=db_fetch_one("SELECT certificate_path FROM employee_training_assignments WHERE id=?",[$id]);if(!$assignment||!$assignment['certificate_path']){http_response_code(404);exit;}
$path=hr_secure_file_path($assignment['certificate_path']);$mime=hr_file_mime($assignment['certificate_path']);$allowed=['application/pdf','image/jpeg','image/png'];if(!$path||!$mime||!in_array($mime,$allowed,true)){http_response_code(404);exit;}
header('Content-Type: '.$mime);header('Content-Length: '.(string)filesize($path));header('Content-Disposition: attachment; filename="training-certificate.' . pathinfo($path,PATHINFO_EXTENSION) . '"');header('Cache-Control: private,no-store');header('X-Content-Type-Options: nosniff');readfile($path);
