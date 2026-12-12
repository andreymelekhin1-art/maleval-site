<?php
/** «Почему не заказали» — клиент одним кликом из письма отмечает причину. Причины копятся в админке. */
error_reporting(E_ALL);
ini_set('display_errors', '0');
require __DIR__ . '/lib.php';
header('X-Robots-Tag: noindex, nofollow');

$email = email_norm((string)b64u_dec((string)($_GET['e'] ?? '')));
$ok = why_check($email, (string)($_GET['s'] ?? ''));
$r = (string)($_GET['r'] ?? '');
$done = false; $chosen = '';
$h = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };

if ($ok) {
    // текст «другой причины» — приходит POST-ом из формы
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
        $txt = (string)($_POST['text'] ?? '');
        why_log($email, 'other', $txt); $done = true; $chosen = 'other';
    } elseif ($r !== '' && isset(WHY_REASONS[$r]) && $r !== 'other') {
        why_log($email, $r);           // обычная причина — засчитываем сразу по клику
        $done = true; $chosen = $r;
    } elseif ($r === 'other') {
        why_log($email, 'other');      // засчитываем «другое», а ниже предложим дописать словами
        $chosen = 'other';
    }
}
$base = $ok ? (SITE_URL . 'why.php?e=' . rawurlencode(b64u($email)) . '&s=' . why_sig($email)) : '';
?><!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Малевал — спасибо за отзыв</title>
<style>body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#111216;color:#fff;display:flex;min-height:100vh;align-items:center;justify-content:center}
.c{max-width:440px;margin:20px;background:#1c1e24;border-radius:24px;padding:28px}h1{font-size:22px;margin:0 0 10px}p{color:rgba(255,255,255,.78);line-height:1.5}
.r{display:flex;flex-direction:column;gap:10px;margin:18px 0 6px}
.r a,.r button{display:block;width:100%;box-sizing:border-box;text-align:left;background:#2a2d35;color:#fff;border:0;border-radius:14px;padding:14px 16px;font:600 15px system-ui;cursor:pointer;text-decoration:none}
.r a:hover,.r button:hover{background:#343843}
textarea{width:100%;box-sizing:border-box;min-height:96px;border-radius:14px;border:1px solid #333;background:#15171c;color:#fff;padding:12px 14px;font:400 15px system-ui;margin-top:6px}
.cta{display:block;background:#fff;color:#111;text-align:center;border-radius:14px;padding:14px;font:700 16px system-ui;text-decoration:none;margin-top:16px}
.muted{color:rgba(255,255,255,.5);font-size:13px}a.link{color:#7fa8ff}</style></head><body><div class="c">
<?php if (!$ok): ?>
  <h1>Ссылка неверная</h1><p>Откройте ссылку из письма целиком. Или просто напишите нам — разберёмся.</p>
  <p style="margin-top:16px"><a class="link" href="<?= $h(SITE_URL) ?>">← На сайт</a></p>
<?php elseif ($done): ?>
  <h1>Спасибо! 🙏</h1>
  <p>Записали<?= $chosen && isset(WHY_REASONS[$chosen]) ? ': «' . $h(WHY_REASONS[$chosen]) . '»' : '' ?>. Это правда помогает нам становиться лучше.</p>
  <p>Если дадите нам второй шанс — промокод <b>ПРИВЕТ</b> даёт −20% на первый заказ. Загрузите фото, он применится сам:</p>
  <a class="cta" href="<?= $h(SITE_URL) ?>">Собрать заказ со скидкой →</a>
<?php elseif ($chosen === 'other'): ?>
  <h1>Расскажите в двух словах</h1>
  <p>Что именно остановило? Нам важна любая мелочь — так мы это починим.</p>
  <form method="post" action="<?= $h($base) ?>">
    <textarea name="text" maxlength="500" placeholder="Например: не нашёл нужный размер, или не понял сроки доставки…" autofocus></textarea>
    <button class="cta" type="submit" style="border:0;cursor:pointer;width:100%">Отправить</button>
  </form>
  <p class="muted" style="margin-top:14px">Уже отметили «другая причина» — можно просто закрыть страницу.</p>
<?php else: ?>
  <h1>Что вас остановило?</h1>
  <p>Вы завели кабинет, но пока не заказали. Подскажите почему — одним нажатием:</p>
  <div class="r">
  <?php foreach (WHY_REASONS as $code => $label): ?>
    <a href="<?= $h($base . '&r=' . $code) ?>"><?= $h($label) ?></a>
  <?php endforeach; ?>
  </div>
  <a class="cta" href="<?= $h(SITE_URL) ?>">Или заказать со скидкой −20% →</a>
<?php endif; ?>
</div></body></html>
