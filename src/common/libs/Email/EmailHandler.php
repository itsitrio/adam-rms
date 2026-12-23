<?php

/**
 * Generic Email Provider that should be extended for each provider
 */
class EmailHandler
{
  /** Why the last email could not be sent, as the provider gave it, or "" */
  public static string $lastError = "";

  /**
   * Why emails can't be sent from here at the moment, or null if they are set up. The providers below answer that an
   * email was sent when they haven't been set up, so check this first if it matters that it was.
   */
  public static function unavailable(): ?string
  {
    global $CONFIGCLASS;
    if ($CONFIGCLASS->get('EMAILS_ENABLED') !== "Enabled") return "Sending email is turned off on this server";
    $provider = $CONFIGCLASS->get('EMAILS_PROVIDER');
    if (!in_array($provider, ["Sendgrid", "Mailgun", "Postmark", "SMTP", "Cloudflare"], true)) return "No email provider has been chosen on this server";
    $missing = $provider == "SMTP" ? !$CONFIGCLASS->get('EMAILS_SMTP_SERVER') : (!$CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY') or ($provider == "Cloudflare" and !$CONFIGCLASS->get('EMAILS_PROVIDERS_CLOUDFLARE_ACCOUNT_ID')));
    if ($missing or !$CONFIGCLASS->get('EMAILS_FROMEMAIL')) return "The email settings on this server aren't finished";
    return null;
  }

  /**
   * Send an email using this provider
   * @param mixed $user The user causing the email to be sent
   * @param mixed $subject Email subject
   * @param mixed $body HTML body to send
   * @param array $options For an email to people outside the app, any of: "to" and "cc" (lists of addresses, instead of
   *   the user's), "replyTo" ([address, name]), "fromName" (instead of the app's), "text" (the plain text version),
   *   "attachments" (each with name, type and data) and "logBody" (what to log instead of the HTML that was sent)
   * @return bool True if sent and logged in the DB, False otherwise
   */
  public static function sendEmail($user, $subject, $body, array $options = []): bool
  {
    throw new Exception("Not Implemented");
    // Actual implementations should call logEmail() after a successful email send
  }

  /**
   * Log the given email in the Database
   * @param mixed $user The user causing the email to be sent
   * @param mixed $subject Email subject
   * @param mixed $body HTML body to send
   * @return bool True if successfully logged, False otherwise
   */
  protected static function logEmail($user, $subject, $body, array $options = []): bool
  {
    global $DBLIB, $CONFIG, $bCMS, $CONFIGCLASS;
    $sqldata = array(
      "users_userid" => $user['userData']['users_userid'],
      "emailSent_html" => $options['logBody'] ?? $body,
      "emailSent_subject" => self::subject($subject, $options),
      "emailSent_sent" => date('Y-m-d G:i:s'),
      "emailSent_fromEmail" => $CONFIGCLASS->get('EMAILS_FROMEMAIL'),
      "emailSent_fromName" => mb_substr($options['fromName'] ?? $CONFIG['PROJECT_NAME'], 0, 200),
      'emailSent_toEmail' => isset($options['to']) ? mb_substr(implode(", ", $options['to']), 0, 200) : $user["userData"]["users_email"],
      'emailSent_toName' => isset($options['to']) ? "" : $user["userData"]["users_name1"] .  ' ' . $user["userData"]["users_name2"]
    );
    $emailid = $DBLIB->insert('emailSent', $sqldata);
    if (!$emailid) return false;
    else return true;
  }

  /** The subject as it is sent: an email with options has a plain text one, not one that may have HTML in it */
  protected static function subject($subject, array $options): string
  {
    global $bCMS;
    return count($options) > 0 ? $subject : $bCMS->cleanString($subject);
  }

  /** The sender, as the providers that take "Name <address>" want it */
  protected static function from(array $options): string
  {
    global $CONFIG, $CONFIGCLASS;
    $name = isset($options['fromName']) ? self::quotedName($options['fromName']) : $CONFIG['PROJECT_NAME'];
    return $name . " <" . $CONFIGCLASS->get('EMAILS_FROMEMAIL') . ">";
  }

  /** A name anyone could have typed, so that it can't be read as another address */
  protected static function quotedName(string $name): string
  {
    return '"' . trim(preg_replace('/[\x00-\x1F\x7F"\\\\<>]+/', " ", $name)) . '"';
  }

  /**
   * Get the domain of the given email address
   * @param string $email
   * @return string Domain
   */
  protected static function domainFromEmail(string $email): string
  {
    return
      substr($email, strpos($email, "@") + 1);
  }
}
