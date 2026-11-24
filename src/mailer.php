<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

/**
 * 寄信（部署決策 #2：PHPMailer + Gmail SMTP）。
 * MAIL_DRIVER=log  ：不真的寄信，把信件寫進 MAIL_LOG_FILE（開發、壓測用，避免用掉 Gmail 額度）
 * MAIL_DRIVER=smtp ：用 PHPMailer 透過 smtp.gmail.com:587 STARTTLS 寄出（帳密放 .env，不得提交）
 * Email 只寄驗證碼與重要通知（A8），其餘一律用站內通知。
 */
function send_mail(string $to, string $subject, string $body): bool
{
    $driver = strtolower(env('MAIL_DRIVER', 'log') ?? 'log');
    if ($driver !== 'smtp') {
        return mail_log_write($to, $subject, $body);
    }
    if (!class_exists(PHPMailer::class)) {
        app_log('error', 'PHPMailer 未載入，請執行 composer install 或設定 PHPMAILER_PATH');
        return false;
    }
    $mail = new PHPMailer(true);
    try {
        $mail->isSMTP();
        $mail->Host = env('MAIL_HOST', 'smtp.gmail.com') ?? 'smtp.gmail.com';
        $mail->Port = (int)(env('MAIL_PORT', '587') ?? 587);
        $mail->SMTPAuth = true;
        $mail->Username = env('MAIL_USERNAME', '') ?? '';
        $mail->Password = env('MAIL_PASSWORD', '') ?? '';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Timeout = 15;
        $from = env('MAIL_FROM', '') ?: $mail->Username;
        $mail->setFrom($from, env('MAIL_FROM_NAME', '二手書媒合平台') ?? '二手書媒合平台');
        $mail->addAddress($to);
        $mail->Subject = $subject;
        $mail->Body = $body;
        $mail->isHTML(false);
        $mail->send();
        return true;
    } catch (Throwable $e) {
        // 不記錄密碼；只記錄收件網域與錯誤訊息
        app_log('error', '寄信失敗', ['to_domain' => substr(strrchr($to, '@') ?: '', 1), 'error' => $mail->ErrorInfo ?: $e->getMessage()]);
        return false;
    }
}

function mail_log_file(): string
{
    return project_path(env('MAIL_LOG_FILE', 'storage/logs/mail.log') ?? 'storage/logs/mail.log');
}

/** 把信件寫成一行 JSON（測試程式會讀這個檔取得驗證碼） */
function mail_log_write(string $to, string $subject, string $body): bool
{
    $line = json_encode(['time' => now(), 'to' => $to, 'subject' => $subject, 'body' => $body], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    return @file_put_contents(mail_log_file(), $line, FILE_APPEND | LOCK_EX) !== false;
}
