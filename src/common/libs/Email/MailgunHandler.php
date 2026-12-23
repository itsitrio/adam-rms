<?php
require_once __dir__ . '/EmailHandler.php';

/**
 * Email handler for Mailgun email service
 */
class MailgunEmailHandler extends EmailHandler
{
  public static function sendEmail($user, $subject, $body, array $options = []): bool
  {
    global $CONFIG, $bCMS, $CONFIGCLASS;

    if ($CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY') == false) {
      trigger_error("Email Provider is Mailgun, but API Key not set", E_USER_WARNING);
      return true;
    }

    $emailFromDomain = parent::domainFromEmail($CONFIGCLASS->get('EMAILS_FROMEMAIL'));

    $mgServer = ($CONFIGCLASS->get('EMAILS_PROVIDERS_MAILGUN_LOCATION')) == "EU" ? "https://api.eu.mailgun.net" : "https://api.mailgun.net";
    $mgClient = \Mailgun\Mailgun::create($CONFIGCLASS->get('EMAILS_PROVIDERS_APIKEY'), $mgServer);
    $userName = $bCMS->cleanString($user["userData"]["users_name1"] .  ' ' . $user["userData"]["users_name2"]);
    $params = array(
      "html" => $body,
      "from" => parent::from($options),
      "to" => $options['to'] ?? $userName . " <" . $user["userData"]["users_email"] . ">",
      "subject" => parent::subject($subject, $options),
    );
    if (!empty($options['text'])) $params['text'] = $options['text'];
    if (!empty($options['cc'])) $params['cc'] = $options['cc'];
    if (!empty($options['replyTo'])) $params['h:Reply-To'] = parent::quotedName($options['replyTo'][1]) . " <" . $options['replyTo'][0] . ">";
    foreach ($options['attachments'] ?? [] as $attachment) $params['attachment'][] = ["fileContent" => $attachment['data'], "filename" => $attachment['name']];

    $response = $mgClient->messages()->send($emailFromDomain, $params);

    if ($response->getStatusCode() == 200) {
      return parent::logEmail($user, $subject, $body, $options);
    }
    self::$lastError = "Mailgun answered " . $response->getStatusCode() . " " . $response->getReasonPhrase();
    return false;
  }
}
