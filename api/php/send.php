<?php
// 1. CORS-Konfiguration für Astro & Live
$allowed_origins = [
    "https://fahrradschmiede-berlin.de",
    "http://localhost",
    "https://fahrradschmiede-berlin.noa-adgnnoa.workers.dev",
    "http://localhost:4321"
];

if (isset($_SERVER['HTTP_ORIGIN']) && in_array($_SERVER['HTTP_ORIGIN'], $allowed_origins, true)) {
    header("Access-Control-Allow-Origin: " . $_SERVER['HTTP_ORIGIN']);
    header("Vary: Origin");
}

header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");
header("Content-Type: application/json; charset=UTF-8");

// Preflight-Request (OPTIONS) direkt abfangen
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit();
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    echo json_encode([
        "status" => "error",
        "message" => "Ungültige Anfrage-Methode."
    ]);
    exit();
}

// A) Honeypot (Bot-Schutz)
if (!empty($_POST['botcheck'])) {
    exit(json_encode([
        "status" => "success",
        "message" => "Vielen Dank für Ihre Nachricht!"
    ]));
}

// B) .ENV Loader (Lädt die Konfiguration aus dem übergeordneten Ordner)
$envPath = dirname(__DIR__) . '/.env';
if (!file_exists($envPath)) {
    $envPath = __DIR__ . '/.env';
}

if (!file_exists($envPath)) {
    http_response_code(500);
    exit(json_encode([
        "status" => "error",
        "message" => "Konfigurationsdatei (.env) wurde auf dem Server nicht gefunden."
    ]));
}

$lines = file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
foreach ($lines as $line) {
    $line = trim($line);
    if ($line === '' || strpos($line, '#') === 0) {
        continue;
    }
    if (strpos($line, '=') !== false) {
        [$name, $value] = explode('=', $line, 2);
        $name = trim($name);
        $value = trim($value);
        if (
            (strlen($value) >= 2) &&
            (($value[0] === '"' && substr($value, -1) === '"') || ($value[0] === "'" && substr($value, -1) === "'"))
        ) {
            $value = substr($value, 1, -1);
        }
        $_ENV[$name] = $value;
    }
}

$mailUser = $_ENV['MAIL_USER'] ?? '';
$mailPass = $_ENV['MAIL_PASS'] ?? '';
$mailPort = intval($_ENV['MAIL_PORT'] ?? 465);
$mailHost = $_ENV['MAIL_HOST'] ?? 'smtp.strato.de';

if ($mailUser === '' || $mailPass === '') {
    http_response_code(500);
    exit(json_encode([
        "status" => "error",
        "message" => "E-Mail-Zugangsdaten in der .env sind unvollständig."
    ]));
}

// C) Daten bereinigen (ohne Header-Injection und ohne HTML-Escaping in Plain-Text)
$cleanHeader = static function (string $val): string {
    return trim(str_replace(["\r", "\n", "\0"], '', strip_tags($val)));
};

$name         = $cleanHeader($_POST['name'] ?? '');
$email        = filter_var(trim($_POST['email'] ?? ''), FILTER_SANITIZE_EMAIL);
$subject_user = $cleanHeader($_POST['subject'] ?? 'Kontaktanfrage');
$message      = trim(strip_tags($_POST['message'] ?? ''));

if ($name === '') {
    $name = 'Unbekannt';
}

if ($subject_user === '') {
    $subject_user = 'Kontaktanfrage';
}

// D) Validierung
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    exit(json_encode([
        "status" => "error",
        "message" => "Die angegebene E-Mail-Adresse ist ungültig. Bitte überprüfen."
    ]));
}

if ($message === '') {
    http_response_code(400);
    exit(json_encode([
        "status" => "error",
        "message" => "Bitte geben Sie eine Nachricht ein."
    ]));
}

// E) PHPMailer einbinden (liegt im api-Ordner; Fallback eine Ebene höher)
$phpmailerPath = is_dir(__DIR__ . '/phpmailer/src/')
    ? __DIR__ . '/phpmailer/src/'
    : dirname(__DIR__) . '/phpmailer/src/';

require $phpmailerPath . 'Exception.php';
require $phpmailerPath . 'PHPMailer.php';
require $phpmailerPath . 'SMTP.php';

$mail = new PHPMailer\PHPMailer\PHPMailer(true);

try {
    $mail->isSMTP();
    $mail->Host       = $mailHost;
    $mail->SMTPAuth   = true;
    $mail->Username   = $mailUser;
    $mail->Password   = $mailPass;
    $mail->Port       = $mailPort;
    $mail->CharSet    = 'UTF-8';
    $mail->isHTML(false);

    if ($mailPort === 587) {
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    } else {
        $mail->SMTPSecure = PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS;
    }

    // Strato-Regel: setFrom muss $mailUser sein
    $mail->setFrom($mailUser, 'Fahrradschmiede Berlin');
    $mail->addAddress($mailUser, 'Fahrradschmiede Berlin');
    $mail->addReplyTo($email, $name);

    $mail->Subject = "Kontaktformular: " . $subject_user;
    $mail->Body    = "NEUE NACHRICHT VOM KONTAKTFORMULAR\n" .
                     "==================================\n" .
                     "VON:      {$name}\n" .
                     "E-MAIL:   {$email}\n" .
                     "BETREFF:  {$subject_user}\n" .
                     "==================================\n\n" .
                     "NACHRICHT:\n{$message}\n";

    $mail->send();

    // F) Automatische Bestätigungsmail an den Sender
    $mail->clearAddresses();
    $mail->clearReplyTos();
    $mail->setFrom($mailUser, 'Fahrradschmiede Berlin');
    $mail->addAddress($email, $name);
    $mail->Subject = "Vielen Dank für Ihre Nachricht an die Fahrradschmiede Berlin!";
    $mail->Body    = "Hallo {$name},\n\n" .
                     "vielen Dank für Ihre Nachricht! Wir haben Ihre Anfrage erhalten und werden uns schnellstmöglich bei Ihnen melden.\n\n" .
                     "Hier ist eine Kopie Ihrer Nachricht:\n" .
                     "--------------------------------------------------\n" .
                     "{$message}\n" .
                     "--------------------------------------------------\n\n" .
                     "Viele Grüße,\n" .
                     "Ihr Fahrradschmiede Berlin Team\n" .
                     "https://fahrradschmiede-berlin.de";
    $mail->send();

    echo json_encode([
        "status" => "success",
        "message" => "Vielen Dank, {$name}! Deine Nachricht wurde erfolgreich versendet. Wir melden uns in Kürze bei dir."
    ]);

} catch (Exception $e) {
    error_log("PHPMailer Fehler in send.php: " . $mail->ErrorInfo);
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "Die Nachricht konnte leider nicht gesendet werden. Bitte versuche es später noch einmal."
    ]);
}