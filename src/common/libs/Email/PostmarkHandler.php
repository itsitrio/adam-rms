<?php
require_once __DIR__ . '/EmailHandler.php';

/**
 * Email handler for Postmark email service
 */
class PostmarkEmailHandler extends EmailHandler
{
  public static function sendEmail($user, $subject, $body, array $options = []): bool
  {
    global $CONFIG, $bCMS, $CONFIGCLASS;

    if ($CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY') == false) {
      trigger_error("Email Provider is Postmark, but API Key not set", E_USER_WARNING);
      return true;
    }

    try {

      $client = new \Postmark\PostmarkClient($CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY'));

      $from_email = parent::from($options);

      $sendResult = $client->sendEmail(
        $from_email,
        isset($options['to']) ? implode(",", $options['to']) : $user["userData"]["users_email"],
        parent::subject($subject, $options),
        $body,
        $options['text'] ?? null,
        replyTo: isset($options['replyTo']) ? parent::quotedName($options['replyTo'][1]) . " <" . $options['replyTo'][0] . ">" : null,
        cc: !empty($options['cc']) ? implode(",", $options['cc']) : null,
        attachments: array_map(fn($attachment) => \Postmark\Models\PostmarkAttachment::fromRawData($attachment['data'], $attachment['name'], $attachment['type']), $options['attachments'] ?? []) ?: null
      );

      if ($sendResult->getErrorCode() == 0) {
        return parent::logEmail($user, $subject, $body, $options);
      }
      self::$lastError = (string) $sendResult->getMessage();
      return false;
    } catch (Exception $e) {
      self::$lastError = $e->getMessage();
      error_log("AnthroRMS - Postmark email could not be sent: " . $e->getMessage());
      return false;
    }
  }
}
