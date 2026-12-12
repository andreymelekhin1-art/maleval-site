<?php
/** Отписка от рассылки по ссылке из письма (и подписка обратно). Почтовые клиенты шлют сюда POST «в один клик». */
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');

$email = email_norm((string)b64u_dec((string)($_GET['e'] ?? '')));
$ok = $email !== '' && hash_equals(unsub_sig($email), (string)($_GET['s'] ?? ''));
$msg = '';
if ($ok && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $back = ($_POST['do'] ?? '') === 'sub';
    news_set($email, $back);
    $msg = $back ? 'Вы снова подписаны на новости и акции. Спасибо!' : 'Готово — вы отписались. Письма о ваших заказах будут приходить как раньше.';
}
$sub = $ok && !isset(unsub_list()[$email]);
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
?><!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Рассылка — Малевал</title>
<style>body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#111216;color:#fff;display:flex;min-height:100vh;align-items:center;justify-content:center}
.c{max-width:420px;margin:20px;background:#1c1e24;border-radius:24px;padding:28px}h1{font-size:22px;margin:0 0 10px}p{color:rgba(255,255,255,.75);line-height:1.45}
button{width:100%;height:50px;border-radius:14px;border:0;font:600 16px system-ui;cursor:pointer;margin-top:8px}.p{background:#fff;color:#111}.s{background:#2a2d35;color:#fff}a{color:#7fa8ff}</style></head><body><div class="c">
<?php if (!$ok): ?>
<h1>Ссылка неверная</h1><p>Откройте ссылку из письма целиком или напишите нам — отпишем вручную.</p>
<?php else: ?>
<h1>Рассылка Малевал</h1>
<?php if ($msg): ?><p><b><?= $h($msg) ?></b></p><?php endif; ?>
<p>Адрес: <?= $h($email) ?></p>
<form method="post"><?php if ($sub): ?><p>Не хотите получать новости и акции?</p><input type="hidden" name="do" value="unsub"><button class="p">Отписаться</button>
<?php else: ?><p>Вы не получаете новости и акции.</p><input type="hidden" name="do" value="sub"><button class="s">Подписаться снова</button><?php endif; ?></form>
<?php endif; ?>
<p style="margin-top:18px"><a href="<?= $h(SITE_URL) ?>">← На сайт</a></p>
</div></body></html>
