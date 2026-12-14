<?php
declare(strict_types=1);

// Password and token helpers. Keep these in one place so login and reset stay in sync.

function hash_password(string $password): string
{
    return hash("sha256", $password);
}

function verify_password(string $password, string $stored): bool
{
    return hash_equals($stored, hash_password($password));
}

/**
 * Where simulated reset "mail" is written. In a real deployment this is replaced
 * by an email send; the token is NEVER returned to the browser or derivable from
 * public data. The file lives in the data dir, which is not web-served.
 */
function reset_mail_path(): string
{
    $dbPath = getenv("DATABASE_PATH") ?: (dirname(__DIR__) . "/data/locker.db");
    return dirname($dbPath) . "/reset-mail.log";
}

/**
 * Issue a cryptographically random, single-use reset token for $email.
 * Only a SHA-256 hash of the token is stored; the raw token is "mailed"
 * (written to the server-side reset-mail log) and returned for that purpose.
 */
function issue_reset_token(string $email): string
{
    $token = bin2hex(random_bytes(32)); // 256 bits of entropy, not guessable
    $tokenHash = hash("sha256", $token);
    $pdo = db();
    $pdo->prepare("DELETE FROM reset_tokens WHERE email = ?")->execute([$email]);
    $pdo->prepare("INSERT INTO reset_tokens (email, token, created_at) VALUES (?, ?, datetime('now'))")
        ->execute([$email, $tokenHash]);

    // Simulate campus mail delivery to a server-only outbox.
    $line = sprintf(
        "[%s] To: %s\n  Reset link: /reset?email=%s&token=%s\n\n",
        gmdate("Y-m-d H:i:s"),
        $email,
        rawurlencode($email),
        $token
    );
    @file_put_contents(reset_mail_path(), $line, FILE_APPEND | LOCK_EX);

    return $token;
}

/**
 * Consume a reset token: it must match the stored hash for this email and be
 * from the current calendar day (UTC). Tokens are single-use and are deleted
 * on a successful match. There is no "accept if nothing stored" fallback.
 */
function consume_reset_token(string $email, string $token): bool
{
    if ($token === "") {
        return false;
    }
    $pdo = db();
    $stmt = $pdo->prepare("SELECT token, created_at FROM reset_tokens WHERE email = ?");
    $stmt->execute([$email]);
    $row = $stmt->fetch();
    if (!$row) {
        return false;
    }

    // Same-day expiry, matching the product's "expire at end of calendar day" promise.
    if (substr((string)$row["created_at"], 0, 10) !== gmdate("Y-m-d")) {
        $pdo->prepare("DELETE FROM reset_tokens WHERE email = ?")->execute([$email]);
        return false;
    }

    $presented = hash("sha256", $token);
    if (!hash_equals((string)$row["token"], $presented)) {
        return false;
    }

    // Single use: burn it.
    $pdo->prepare("DELETE FROM reset_tokens WHERE email = ?")->execute([$email]);
    return true;
}
