<?php
require __DIR__.'/../src/bootstrap.php';
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
if($argc<5){fwrite(STDERR,"Usage: php bin/create-user.php <institution-slug> <email> <role:user|super_user|admin> <display name>\n");exit(2);}
[$script,$slug,$email,$role,$name]=$argv;if(!in_array($role,['user','super_user','admin'],true)){fwrite(STDERR,"Role must be user, super_user, or admin.\n");exit(2);}
if(!filter_var($email,FILTER_VALIDATE_EMAIL)){fwrite(STDERR,"Enter a valid email address.\n");exit(2);}
$q=db()->prepare('SELECT id FROM institutions WHERE slug=? AND active=1');$q->execute([$slug]);$iid=$q->fetchColumn();if(!$iid){fwrite(STDERR,"Institution not found; add it first.\n");exit(1);}
$q=db()->prepare('INSERT INTO users(institution_id,email,display_name,password_hash,role,active) VALUES(?,?,?,?,?,0)');$q->execute([$iid,strtolower($email),$name,password_hash(bin2hex(random_bytes(32)),PASSWORD_DEFAULT),$role]);$userId=(int)db()->lastInsertId();
if(!send_account_verification_link($userId)){$remove=db()->prepare('DELETE FROM users WHERE id=? AND active=0');$remove->execute([$userId]);fwrite(STDERR,"The verification email could not be sent; the pending account was removed. Check mail configuration and try again.\n");exit(1);}
echo "Pending user created. A verification link was sent to ".strtolower($email).".\n";
