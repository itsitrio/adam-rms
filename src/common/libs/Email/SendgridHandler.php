<?php
require_once __DIR__ . '/EmailHandler.php';

/**
 * Email handler for Sendgrid email service
 */
class SendgridEmailHandler extends EmailHandler
{
  public static function sendEmail($user, $subject, $body, array $options = []): bool
  {
    global $CONFIG, $bCMS, $CONFIGCLASS;

    if ($CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY') == false) {
      trigger_error("Email Provider is Sendgrid, but API Key not set", E_USER_WARNING);
      return true;
    }

    $email = new \SendGrid\Mail\Mail();
    $email->setFrom($CONFIGCLASS->get('EMAILS_FROMEMAIL'), $options['fromName'] ?? $CONFIG['PROJECT_NAME']);
    $email->setSubject(parent::subject($subject, $options));  //Subject should be escaped
    if (isset($options['to'])) foreach ($options['to'] as $address) $email->addTo($address);
    else $email->addTo($user["userData"]["users_email"], $user["userData"]["users_name1"] .  ' ' . $user["userData"]["users_name2"]);
    foreach ($options['cc'] ?? [] as $address) $email->addCc($address);
    if (isset($options['replyTo'])) $email->setReplyTo($options['replyTo'][0], $options['replyTo'][1]);
    foreach ($options['attachments'] ?? [] as $attachment) $email->addAttachment(base64_encode($attachment['data']), $attachment['type'], $attachment['name'], "attachment");
    if (!empty($options['text'])) $email->addContent("text/plain", $options['text']); //Plain text has to come first
    $email->addContent("text/html", $body);
    $sendgrid = new \SendGrid($CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY'));
    $response = $sendgrid->send($email);
    if ($response->statusCode() == 202) {
      return parent::logEmail($user, $subject, $body, $options);
    }
    self::$lastError = "SendGrid answered " . $response->statusCode() . (($message = json_decode($response->body(), true)['errors'][0]['message'] ?? "") !== "" ? ": " . $message : "");
    return false;
  }
}
