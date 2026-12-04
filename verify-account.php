<?php
require __DIR__.'/src/bootstrap.php';
header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');

$token=trim((string)($_POST['token']??$_GET['token']??''));
$tokenHash=preg_match('/^[a-f0-9]{64}$/i',$token)?hash('sha256',$token):'';
$password=(string)($_POST['password']??'');
$confirmation=(string)($_POST['password_confirmation']??'');
$error='';$valid=false;
if($tokenHash!==''){$q=db()->prepare('SELECT 1 FROM account_verification_tokens t JOIN users u ON u.id=t.user_id JOIN institutions i ON i.id=u.institution_id WHERE t.token_hash=? AND t.used_at IS NULL AND t.expires_at>UTC_TIMESTAMP() AND u.active=0 AND i.active=1 LIMIT 1');$q->execute([$tokenHash]);$valid=(bool)$q->fetchColumn();}

if($_SERVER['REQUEST_METHOD']==='POST'){
 csrf_check();
 if(!$valid)$error='This verification link is invalid or has expired. Ask an administrator to resend the invitation.';
 elseif(strlen($password)<8||strlen($password)>4096)$error='Choose a password between 8 and 4,096 characters.';
 elseif(!hash_equals($password,$confirmation))$error='The passwords do not match.';
 else{
  $pdo=db();$pdo->beginTransaction();
  try{
   $q=$pdo->prepare('SELECT t.id,t.user_id FROM account_verification_tokens t JOIN users u ON u.id=t.user_id JOIN institutions i ON i.id=u.institution_id WHERE t.token_hash=? AND t.used_at IS NULL AND t.expires_at>UTC_TIMESTAMP() AND u.active=0 AND i.active=1 FOR UPDATE');$q->execute([$tokenHash]);$record=$q->fetch();
   if(!$record){$pdo->rollBack();$valid=false;$error='This verification link is invalid or has expired. Ask an administrator to resend the invitation.';}
   else{$update=$pdo->prepare('UPDATE users SET password_hash=?,active=1,failed_login_count=0,locked_until=NULL WHERE id=? AND active=0');$update->execute([password_hash($password,PASSWORD_DEFAULT),(int)$record['user_id']]);$consume=$pdo->prepare('UPDATE account_verification_tokens SET used_at=UTC_TIMESTAMP() WHERE id=? AND used_at IS NULL');$consume->execute([(int)$record['id']]);$remove=$pdo->prepare('DELETE FROM account_verification_tokens WHERE user_id=? AND id<>?');$remove->execute([(int)$record['user_id'],(int)$record['id']]);$pdo->commit();$_SESSION=[];session_regenerate_id(true);$_SESSION['flash']=['Your email is verified and your account is active. Sign in with your new password.','success'];redirect('login.php');}
  }catch(Throwable $exception){if($pdo->inTransaction())$pdo->rollBack();throw $exception;}
 }
}

render_start('Verify Your Account');
echo '<section class="login card"><h1>Verify your account</h1>';
if($valid){echo '<p>Confirm your email address and choose a password to activate your WRLC Claims Tracker account.</p>';if($error!=='')echo '<div class="flash error">'.h($error).'</div>';echo '<form method="post"><input type="hidden" name="_csrf" value="'.h(csrf_token()).'"><input type="hidden" name="token" value="'.h($token).'"><label>Password<input type="password" name="password" minlength="8" maxlength="4096" autocomplete="new-password" required autofocus></label><label>Confirm password<input type="password" name="password_confirmation" minlength="8" maxlength="4096" autocomplete="new-password" required></label><button>Verify email and activate account</button></form>';}
else{echo '<div class="flash error">'.h($error!==''?$error:'This verification link is invalid or has expired. Ask an administrator to resend the invitation.').'</div>';}
echo '<p class="login-about"><a href="login.php">Return to sign in</a></p></section>';
render_end();
