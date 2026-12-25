<?php
require_once __DIR__ . '/../Branding/branding.php';
$configStructureArray = [
  "ROOTURL" => [
    "form" => [
      "type" => "url", // The type of field this is (secret, text, number, url, select)
      "default" => function () { // Default value for the text box
        return 'http://' . $_SERVER['HTTP_HOST'];
      },
      "name" => "Root URL", // The name of the field to be shown to the user
      "description" => "The URL of the site that is used as a point of reference for all links and emails. This is an important URL, because if it is misconfigured it will prevent you from logging in. It is probably https://yourdomain.com or https://yourdomain.com/adamrms or http://localhost:8080. It must not end in a trailing slash.", // A description of the field to be shown to the user
      "group" => "General", // The group this field belongs to
      "required" => true, // Is this value required? Or can it be left blank
      "maxlength" => 255, // This is the maximum length of the string (if of string type)
      "minlength" => 10, // This is the minimum length of the string (if of string type)
      "options" => [], // An array of options that can be selected for a select dropdown
      "verifyMatch" => function ($value, $options) { // A filter which takes the value provided by the user, the options array in the config, and returns an array with the following keys: valid, value, error
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue !== false) return ["valid" => true, "value" => rtrim($checkedValue, '/'), "error" => null];
        else return ["valid" => false, "value" => null, "error" => "Invalid URL"];
      },
    ],
    "specialRequest" => false, // Should this value by downloaded for every single pageload? True is reccomended for values that are used by every single page or are used by twig, and so should be taken from the database in a bulk call to improve performance
    "default" => false, // Default value if one is not in the database (false to fail if not in database)
    "envFallback" => "CONFIG_ROOTURL", // If the value isn't in the database, use this environment variable (false to not use one)
  ],
  "TIMEZONE" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Europe/London";
      },
      "name" => "Timezone",
      "group" => "General",
      "description" => "The timezone to use for AnthroRMS",
      "required" => true,
      "maxlength" => 1000,
      "minlength" => 1,
      "options" => DateTimeZone::listIdentifiers(DateTimeZone::ALL),
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid timezone"];
      }
    ],
    "specialRequest" => false,
    "default" => "Europe/London",
    "envFallback" => false,
  ],
  "EMAILS_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Email sending",
      "group" => "Email",
      "description" => "Should AnthroRMS send emails to users? If this is enabled then a provider must be setup below. Enabling this option will also require users to verify their email addresses on signup.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_EMAILS_ENABLED",
  ],
  "EMAILS_PROVIDER" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "SMTP";
      },
      "name" => "Email provider",
      "group" => "Email",
      "description" => "Which provider should AnthroRMS use to send emails to users? This option is ignored if email sending is disabled.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 4,
      "options" => ["Sendgrid", "Mailgun", "Postmark", "SMTP", "Cloudflare"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "SMTP",
    "envFallback" => "CONFIG_EMAILS_PROVIDER",
  ],
  "EMAILS_FROMEMAIL" => [
    "form" => [
      "type" => "email",
      "default" => function () {
        return "adamrms@example.com";
      },
      "name" => "From email address",
      "group" => "Email",
      "description" => "The email address to send emails from",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_EMAIL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid email address"];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_EMAILS_FROM_EMAIL",
  ],
  "EMAILS_PROVIDERS_APIKEY" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "";
      },
      "name" => "Email Service API key",
      "group" => "Email",
      "description" => "If Sendgrid, Mailgun, Postmark or Cloudflare is selected above, the API key/token to use to send emails",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "bCMS__SendGridAPIKEY",
  ],
  "EMAILS_PROVIDERS_MAILGUN_LOCATION" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "";
      },
      "name" => "Mailgun Server Location",
      "group" => "Email",
      "description" => "If Mailgun is selected above, whether to use the US or EU Mailgun servers",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => ["US", "EU"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "EMAILS_PROVIDERS_CLOUDFLARE_ACCOUNT_ID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Cloudflare Account ID",
      "group" => "Email",
      "description" => "If Cloudflare is selected above, the Cloudflare Account ID to use for sending emails",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_EMAILS_CLOUDFLARE_ACCOUNT_ID",
  ],
  "EMAILS_SMTP_SERVER" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "smtp.example.com";
      },
      "name" => "SMTP server address",
      "group" => "Email",
      "description" => "If SMTP is selected above, the SMTP server to send emails from",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_EMAILS_SMTP_SERVER",
  ],
  "EMAILS_SMTP_USERNAME" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "user@example.com";
      },
      "name" => "SMTP server username",
      "group" => "Email",
      "description" => "If SMTP is selected above, the username to connect to the SMTP server with",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "EMAILS_SMTP_PASSWORD" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "password";
      },
      "name" => "SMTP server password",
      "group" => "Email",
      "description" => "If SMTP is selected above, the password to connect to the SMTP server with",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "EMAILS_SMTP_PORT" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 465;
      },
      "name" => "SMTP server port",
      "group" => "Email",
      "description" => "If SMTP is selected above, the port to connect to the SMTP server on",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => 465,
    "envFallback" => "CONFIG_EMAILS_SMTP_PORT",
  ],
  "EMAILS_SMTP_ENCRYPTION" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "SSL";
      },
      "name" => "SMTP encryption type",
      "group" => "Email",
      "description" => "If SMTP is selected above, the encryption type to use when connecting to the SMTP server",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => ["None", "SSL", "TLS"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "SSL",
    "envFallback" => false,
  ],
  "EMAILS_FOOTER" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Email Footer",
      "group" => "Email",
      "description" => "Footer for emails.",
      "required" => false,
      "maxlength" => 65535,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => true,
    "default" => "<br/>AnthroRMS is a fully-featured asset, project and rental management platform for Theatre, AV & Broadcast. To find out more about what it could do for your business, visit <a href=\"https://github.com/itsitrio/adam-rms\">github.com/itsitrio/adam-rms</a>.",
    "envFallback" => false,
  ],
  "ERRORS_PROVIDERS_SENTRY" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return "";
      },
      "name" => "Sentry.io API key",
      "group" => "Error Handling",
      "description" => "The Sentry.io API key to use to send log errors to Sentry.io - this is normally only used if you are developing AnthroRMS",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => null];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => "bCMS__SENTRYLOGIN",
  ],
  "AUTH_SIGNUP_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Enabled";
      },
      "name" => "User Signup",
      "group" => "Security & Login",
      "description" => "Can new users create an account? Disabling this means new users can't sign up themselves.",
      "required" => true,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Enabled",
    "envFallback" => "CONFIG_SIGNUP_ENABLED",
  ],
  "AUTH_JWTKey" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        $characters = 'ABCDEFGHKMNOPQRSTUVWXYZ0123456789';
        $charactersLength = strlen($characters);
        $randomString = '';
        for ($i = 0; $i < 64; $i++) {
          $randomString .= $characters[rand(0, $charactersLength - 1)];
        }
        return $randomString;
      },
      "name" => "JWT Key",
      "group" => "Security & Login",
      "description" => "The JWT key to use for signing JWTs. This should be a random value that you keep secret of 64 characters. If you are setting up AnthroRMS for the first time, then the default generated value will be fine. Changing this later will invalidate all existing JWTs.",
      "required" => true,
      "maxlength" => 64,
      "minlength" => 64,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => "/^[A-Z0-9]+$/"]]);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => null, "error" => "Invalid JWT key"];
      }
    ],
    "specialRequest" => false,
    "default" => false,
    "envFallback" => "CONFIG_AUTH_JWTKey",
  ],
  "AUTH_NEXTHASH" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "sha256";
      },
      "name" => "Next password hashing algorithm",
      "group" => "Security & Login",
      "description" => "The hashing algorithm to use for new passwords. Changing this will not require users to change their passwords, but it will change the hashing algorithm the next time a given user changes their password.",
      "required" => false,
      "maxlength" => 6,
      "minlength" => 6,
      "options" => ["sha256", "sha512"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid hashing algorithm"];
      }
    ],
    "specialRequest" => false,
    "default" => "sha256",
    "envFallback" => false,
  ],
  "CSP_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Content Security Policy",
      "group" => "Security & Login",
      "description" => "Whether to send a Content-Security-Policy header with every page response. Enabling this improves security. Your file storage endpoints are allowed automatically; anything else your pages load from another site (such as an analytics script) must be listed in the extra sources setting below.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 5,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_CSP_ENABLED",
  ],
  "CSP_EXTRA_SOURCES" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Content Security Policy extra sources",
      "group" => "Security & Login",
      "description" => "Extra sites that pages may load scripts, styles, fonts, images and frames from and connect to when the Content Security Policy is enabled, separated by spaces (400 characters at most). For example: https://analytics.example.com https://*.example.org",
      "required" => false,
      "maxlength" => 400, // Each source goes into six directives of the header, and proxies limit how large a response's headers can be (nginx: 4k or 8k by default)
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $sources = preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($sources as $source) {
          if (!preg_match('/^((https?|wss?):\/\/)?(\*\.)?[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)*(:\d{1,5})?$/', $source)) return ["valid" => false, "value" => null, "error" => "Each source must be a site address such as https://example.com or https://*.example.com"];
        }
        return ["valid" => true, "value" => implode(" ", $sources), "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => "CONFIG_CSP_EXTRA_SOURCES",
  ],
  "AUTH_PROVIDERS_GOOGLE_KEYS_ID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Google Auth Key",
      "group" => "Authentication",
      "description" => "The ID key for Google authentication. When configuring Google authentication, set the redirect URIs to https://YOURROOTURL/login/oauth/google.php and https://YOURROOTURL/api/account/oauth-link/google.php",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AUTH_PROVIDERS_GOOGLE_KEYS_SECRET" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return null;
      },
      "name" => "Google Auth Secret",
      "group" => "Authentication",
      "description" => "The secret key for Google authentication.",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AUTH_PROVIDERS_GOOGLE_SCOPE" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return 'https://www.googleapis.com/auth/userinfo.profile https://www.googleapis.com/auth/userinfo.email';
      },
      "name" => "Google Auth Scope",
      "group" => "Authentication",
      "description" => "The scope for Google authentication. You would only usually change this if you are developing AnthroRMS.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => 'https://www.googleapis.com/auth/userinfo.profile https://www.googleapis.com/auth/userinfo.email',
    "envFallback" => false,
  ],
  "AUTH_PROVIDERS_MICROSOFT_APP_ID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Microsoft Auth App ID",
      "group" => "Authentication",
      "description" => "The App ID key for Microsoft authentication. When configuring Microsoft authentication, set the redirect URIs to https://YOURROOTURL/login/oauth/microsoft.php and https://YOURROOTURL/api/account/oauth-link/microsoft.php",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AUTH_PROVIDERS_MICROSOFT_KEYS_SECRET" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return null;
      },
      "name" => "Microsoft Auth Secret",
      "group" => "Authentication",
      "description" => "The secret key for Microsoft authentication.",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],
  "PROJECT_NAME" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "AnthroRMS";
      },
      "name" => "Whitelabel project name override",
      "description" => "What do you call AnthroRMS within your organisation?",
      "group" => "Customisation",
      "required" => false,
      "maxlength" => 20,
      "minlength" => 2,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_REGEXP, ["options" => ["regexp" => "/^[a-zA-Z0-9_ ]+$/"]]);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => null, "error" => "Invalid name"];
      }
    ],
    "specialRequest" => false,
    "default" => "AnthroRMS",
    "envFallback" => "CONFIG_PROJECT_NAME",
  ],
  "LINKS_USERGUIDEURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return "https://open-source.adam-rms.com/docs/v1/user-guide/";
      },
      "name" => "User guide URL",
      "group" => "Customisation",
      "description" => "The URL of the user guide, which is linked to from the help buttons",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid URL"];
      }
    ],
    "specialRequest" => false,
    "default" => "https://open-source.adam-rms.com/docs/v1/user-guide/",
    "envFallback" => false,
  ],
  "LINKS_SUPPORTURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return "https://open-source.adam-rms.com/support/";
      },
      "name" => "Support URL",
      "group" => "Customisation",
      "description" => "The URL for links to the support page",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid URL"];
      }
    ],
    "specialRequest" => false,
    "default" => "https://open-source.adam-rms.com/support/",
    "envFallback" => false,
  ],
  "LINKS_TERMSOFSERVICEURL" => [
    "form" => [
      "type" => "url",
      "default" => function () {
        return null;
      },
      "name" => "Terms of service URL",
      "group" => "Customisation",
      "description" => "The URL to the terms of service page. This is linked to from the login page. If this is not set, the link will not be shown.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $checkedValue = filter_var($value, FILTER_VALIDATE_URL);
        if ($checkedValue) return ["valid" => true, "value" => $checkedValue, "error" => null];
        else return ["valid" => false, "value" => "", "error" => "Invalid URL"];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "FOOTER_ANALYTICS" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Analytics Tracking Links",
      "group" => "Customisation",
      "description" => "Code to insert into the footer of all pages, such as a Google Analytics tracking link",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "ANALYTICS_RETENTION_DAYS" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return 90;
      },
      "name" => "Days to keep page view history",
      "group" => "Customisation",
      "description" => "Every page view and API call is recorded for the server analytics pages. Records older than this many days are deleted automatically, a few thousand at a time. Set to 0 to keep them forever.",
      "required" => false,
      "maxlength" => 5,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $valid = ctype_digit((string) $value);
        return ["valid" => $valid, "value" => $valid ? intval($value) : "", "error" => $valid ? '' : "Must be a whole number of days, or 0 to keep records forever"];
      }
    ],
    "specialRequest" => false,
    "default" => 90,
    "envFallback" => "CONFIG_ANALYTICS_RETENTION_DAYS",
  ],
  // White-label branding, set on server/branding.php - see libs/Branding/branding.php. Empty means the built-in look.
  "BRANDING_LOGIN_LOGO" => brandingImageConfig("Login page logo", "Shown at the top of the login, sign-up and password pages, on a white box. Up to 5em high. Leave empty for the AnthroRMS logo."),
  "BRANDING_ICON" => brandingImageConfig("Icon", "The small square icon beside the site name at the top of the menu, on a light background. Leave empty for the AnthroRMS icon."),
  "BRANDING_ICON_DARK" => brandingImageConfig("Icon for dark themes", "The menu icon for people using a dark theme. Leave empty to use the icon above (or, if that is empty too, the AnthroRMS icon)."),
  "BRANDING_FAVICON" => brandingImageConfig("Favicon", "The icon in the browser tab, 32x32 pixels or larger (PNG, ICO or SVG). Leave empty for the AnthroRMS favicons."),
  "BRANDING_APP_ICON" => brandingImageConfig("Home screen icon", "The icon a phone or tablet shows when the site is added to its home screen, 180x180 pixels. Leave empty to use the favicon above (or, if that is empty too, the AnthroRMS icons)."),
  "BRANDING_LOGIN_BACKGROUND" => brandingImageConfig("Login page background image", "Covers the whole login page behind the box. Leave empty for the AnthroRMS spotlight."),
  "BRANDING_LOGIN_BACKGROUND_COLOUR" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Login page background colour",
      "group" => "Branding",
      "description" => "A colour such as #1a2b3c for the login page, shown instead of the AnthroRMS spotlight (and behind the background image while it loads). Leave empty for the spotlight.",
      "required" => false,
      "maxlength" => 7,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (brandingValidColour($value)) return ["valid" => true, "value" => strtolower($value), "error" => null];
        return ["valid" => false, "value" => null, "error" => "Enter a colour as # and six hexadecimal digits, such as #1a2b3c"];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_LAYOUT" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return array_key_first(BRANDING_LOGIN_LAYOUTS);
      },
      "name" => "Login page layout",
      "group" => "Branding",
      "description" => "Where the login box sits on a computer screen. A box floats over the background, in the middle or towards one side. A panel is a white column the full height of the page, with the background filling the rest. Phones always show the box in the centre.",
      "required" => false,
      "maxlength" => 30,
      "minlength" => 0,
      "options" => array_keys(BRANDING_LOGIN_LAYOUTS),
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Box in the centre",
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_HEADING" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Login page heading",
      "group" => "Branding",
      "description" => "A heading under the logo on the login page, such as a welcome. Leave empty for none.",
      "required" => false,
      "maxlength" => 100,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => trim($value), "error" => null];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_MESSAGE" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Login page message",
      "group" => "Branding",
      "description" => "A line of text under the heading, such as who to contact for an account. Leave empty for none.",
      "required" => false,
      "maxlength" => 500,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => trim($value), "error" => null];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_LINK_TEXT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Login page link text",
      "group" => "Branding",
      "description" => "The words of an extra link at the bottom of the login page, such as Help. It is shown when both this and its address are set.",
      "required" => false,
      "maxlength" => 40,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => trim($value), "error" => null];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_LINK_URL" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Login page link address",
      "group" => "Branding",
      "description" => "Where the extra link goes (http:// or https://).",
      "required" => false,
      "maxlength" => 500,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (brandingValidLink($value)) return ["valid" => true, "value" => $value, "error" => null];
        return ["valid" => false, "value" => null, "error" => "Enter an http:// or https:// address"];
      }
    ],
    "specialRequest" => false,
    "default" => null,
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_ABOUT_URL" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "https://github.com/itsitrio/adam-rms";
      },
      "name" => "Login page About link",
      "group" => "Branding",
      "description" => "Where the About link at the bottom of the login page goes (http:// or https://). Leave empty to hide the link.",
      "required" => false,
      "maxlength" => 500,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (brandingValidLink($value)) return ["valid" => true, "value" => $value, "error" => null];
        return ["valid" => false, "value" => null, "error" => "Enter an http:// or https:// address"];
      }
    ],
    "specialRequest" => false,
    "default" => "https://github.com/itsitrio/adam-rms",
    "envFallback" => false,
  ],
  "BRANDING_LOGIN_VERSION" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Show";
      },
      "name" => "Version number on the login page",
      "group" => "Branding",
      "description" => "Whether the login page shows the AnthroRMS version number in its bottom corner.",
      "required" => false,
      "maxlength" => 4,
      "minlength" => 0,
      "options" => ["Show", "Hide"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Show",
    "envFallback" => false,
  ],
  "BRANDING_EMAIL_LOGO" => brandingImageConfig("Email logo", "The logo at the top of every email, on a dark grey (#222222) background, shown 200 pixels wide. Must be reachable from the internet, not a private address. Leave empty for the white AnthroRMS logo."),
  "BRANDING_LABEL_LOGO" => brandingImageConfig("Barcode label logo", "The platform logo businesses can choose to print on asset barcode labels. Leave empty for the AnthroRMS logo."),
  "FILES_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "File storage enabled",
      "group" => "File Storage",
      "description" => "Whether file storage is enabled or disabled. If disabled, AnthroRMS will not allow users to upload files.",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Disabled",
    "envFallback" => "CONFIG_FILES_ENABLED",
  ],
  "FILES_STORAGE_DRIVER" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "S3";
      },
      "name" => "File storage driver",
      "group" => "File Storage",
      "description" => "Where uploaded files are kept: in an S3-compatible bucket (AWS S3, Backblaze B2, Cloudflare R2, MinIO etc.), or in a folder on this server (Local), which needs no other service. Changing this only affects new uploads - existing files stay where they are, and can be moved on the File storage page of the server admin, which can also add more storage locations, make one of those the default (shown here by its number), and send files of a business, a kind or a size to another.",
      "required" => false,
      "maxlength" => 10,
      "minlength" => 1,
      "options" => ["S3", "Local"],
      "verifyMatch" => function ($value, $options) {
        $location = FileStorage::find($value); //One of the options, or the id of a storage location
        if ($location?->isReadOnly()) return ["valid" => false, "value" => null, "error" => "A read-only storage location takes no new files"];
        if ($location?->isBackup()) return ["valid" => false, "value" => null, "error" => $location->whyNoNewFiles()];
        if ($location !== null and $location->isPublic()) return ["valid" => false, "value" => null, "error" => "A public storage location only holds the kinds of file rules send there"];
        $valid = $location !== null;
        return ["valid" => $valid, "value" => $value, "error" => $valid ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "S3",
    "envFallback" => "CONFIG_FILES_STORAGE_DRIVER",
  ],
  "FILES_LOCAL_PATH" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return dirname(__DIR__, 4) . "/storage";
      },
      "name" => "Local file storage folder",
      "group" => "File Storage",
      "description" => "For the Local storage driver: the absolute path of the folder on this server to keep uploaded files in. It must be writable by the web server, should be outside the web root, and should be backed up. In Docker, mount a volume here.",
      "required" => false,
      "maxlength" => 1024,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $value = rtrim(trim($value), "/\\");
        if (!preg_match('#^(/|[A-Za-z]:[\\\\/])#', $value)) return ["valid" => false, "value" => null, "error" => "The folder must be an absolute path"];
        if (!is_dir($value) and !@mkdir($value, 0775, true)) return ["valid" => false, "value" => null, "error" => "The folder doesn't exist and couldn't be created"];
        if (!is_writable($value)) return ["valid" => false, "value" => null, "error" => "The web server can't write to the folder"];
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => dirname(__DIR__, 4) . "/storage",
    "envFallback" => "CONFIG_FILES_LOCAL_PATH",
  ],
  // The rules that send some new files to the other driver, which have their own page, server/fileStorage.php: see FileStorage::rules()
  "FILES_STORAGE_KINDS" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "";
      },
      "name" => "Storage driver for each kind of file",
      "group" => "File Storage Rules",
      "description" => "The kinds of file kept somewhere other than the file storage driver, as JSON: the file type's number, then S3 or Local.",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        $kinds = json_decode($value, true);
        if (!is_array($kinds)) return ["valid" => false, "value" => null, "error" => "Not a list of kinds of file"];
        foreach ($kinds as $kind => $driver) {
          if (FileStorage::find($driver)?->isReadOnly()) return ["valid" => false, "value" => null, "error" => "A read-only storage location takes no new files"];
          if (FileStorage::find($driver)?->isBackup()) return ["valid" => false, "value" => null, "error" => FileStorage::find($driver)->whyNoNewFiles()];
          if (isset(FileStorage::KINDS[$kind]) and FileStorage::find($driver)?->accepts($kind) === false) return ["valid" => false, "value" => null, "error" => FileStorage::KINDS[$kind] . " need a login, so can't be kept in a public storage location"];
          if (!isset(FileStorage::KINDS[$kind]) or FileStorage::find($driver) === null) return ["valid" => false, "value" => null, "error" => "Unknown kind of file or storage driver"];
        }
        return ["valid" => true, "value" => json_encode((object) $kinds), "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => "",
    "envFallback" => "CONFIG_FILES_STORAGE_KINDS",
  ],
  "FILES_STORAGE_LARGE_MB" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return "0";
      },
      "name" => "Size of a large file, in megabytes",
      "group" => "File Storage Rules",
      "description" => "Files of at least this size are kept by the driver for large files. 0 for no such rule.",
      "required" => false,
      "maxlength" => 24,
      "minlength" => 1,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (!is_numeric($value) or $value < 0 or $value > 1000000) return ["valid" => false, "value" => null, "error" => "The size must be a number of megabytes, or 0"];
        return ["valid" => true, "value" => (string) (float) $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => "0",
    "envFallback" => "CONFIG_FILES_STORAGE_LARGE_MB",
  ],
  "FILES_STORAGE_LARGE_DRIVER" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "S3";
      },
      "name" => "Storage driver for large files",
      "group" => "File Storage Rules",
      "description" => "Where files of at least the size of a large file are kept.",
      "required" => false,
      "maxlength" => 10,
      "minlength" => 1,
      "options" => ["S3", "Local"],
      "verifyMatch" => function ($value, $options) {
        $location = FileStorage::find($value); //One of the options, or the id of a storage location
        if ($location?->isReadOnly()) return ["valid" => false, "value" => null, "error" => "A read-only storage location takes no new files"];
        if ($location?->isBackup()) return ["valid" => false, "value" => null, "error" => $location->whyNoNewFiles()];
        if ($location !== null and $location->isPublic()) return ["valid" => false, "value" => null, "error" => "A public storage location only holds the kinds of file rules send there"];
        $valid = $location !== null;
        return ["valid" => $valid, "value" => $value, "error" => $valid ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "S3",
    "envFallback" => "CONFIG_FILES_STORAGE_LARGE_DRIVER",
  ],
  "FILES_TRANSFER_MODE" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Direct";
      },
      "name" => "File transfer mode",
      "group" => "File Storage",
      "description" => "Direct: browsers upload to and download from the storage bucket themselves, using the browser endpoint. Server: every upload and download goes through AnthroRMS, which talks to the bucket using the server endpoint, so the bucket never needs to be reachable from (or visible to) browsers. Server mode uses more of this server's bandwidth.",
      "required" => false,
      "maxlength" => 6,
      "minlength" => 6,
      "options" => ["Direct", "Server"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Direct",
    "envFallback" => "CONFIG_FILES_TRANSFER_MODE",
  ],
  "FILES_UPLOAD_MAX_MB" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return "1024";
      },
      "name" => "Largest file uploaded through the server, in megabytes",
      "group" => "File Storage",
      "description" => "The largest file that can be uploaded through AnthroRMS, for files that don't go straight from the browser to a bucket. Files over 25MB are sent in parts, which are put together in this server's temporary folder, so it needs that much free space for each file being uploaded. 25 turns uploads in parts off.",
      "required" => false,
      "maxlength" => 24,
      "minlength" => 1,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (!is_numeric($value) or $value < 25 or $value > 1048576) return ["valid" => false, "value" => null, "error" => "The largest file must be a number of megabytes from 25 to 1048576"];
        return ["valid" => true, "value" => (string) (float) $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => "1024",
    "envFallback" => "CONFIG_FILES_UPLOAD_MAX_MB",
  ],
  "FILES_UPLOAD_PART_MB" => [
    "form" => [
      "type" => "number",
      "default" => function () {
        return "10";
      },
      "name" => "Size of each part of a large upload, in megabytes",
      "group" => "File Storage",
      "description" => "How much of a large file is sent in one request, when it is uploaded through AnthroRMS. Lower it if a proxy in front of the server refuses requests of this size. PHP's upload_max_filesize and post_max_size settings can make parts smaller than this, but not larger.",
      "required" => false,
      "maxlength" => 24,
      "minlength" => 1,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if (!is_numeric($value) or $value < 0.1 or $value > 1024) return ["valid" => false, "value" => null, "error" => "The size of a part must be a number of megabytes from 0.1 to 1024"];
        return ["valid" => true, "value" => (string) (float) $value, "error" => ''];
      }
    ],
    "specialRequest" => false,
    "default" => "10",
    "envFallback" => "CONFIG_FILES_UPLOAD_PART_MB",
  ],
  "AWS_S3_KEY" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return getenv('bCMS__AWS_SERVER_KEY');
      },
      "name" => "AWS Server Key",
      "group" => "File Storage",
      "description" => "The AWS server key.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_S3_KEY",
  ],

  "AWS_S3_SECRET" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return null;
      },
      "name" => "AWS Server Secret Key",
      "group" => "File Storage",
      "description" => "The AWS server secret key.",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_S3_SECRET",
  ],

  "AWS_S3_BUCKET" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS S3 Bucket Name",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket name.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_S3_BUCKET",
  ],

  "AWS_S3_BROWSER_ENDPOINT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "https://s3.us-east-1.amazonaws.com";
      },
      "name" => "AWS S3 Bucket Browser Endpoint",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket endpoint, which must be accessible over the internet for user browsers to upload files",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "https://s3.us-east-1.amazonaws.com",
    "envFallback" => "CONFIG_AWS_S3_BROWSER_ENDPOINT",
  ],
  "AWS_S3_SERVER_ENDPOINT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "https://s3.us-east-1.amazonaws.com";
      },
      "name" => "AWS S3 Bucket Server Endpoint",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket endpoint for the server to use to upload files - this is almost certainly the same as the above, except in some very specific circumstances such as running in docker containers.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "https://s3.us-east-1.amazonaws.com",
    "envFallback" => "CONFIG_AWS_S3_SERVER_ENDPOINT",
  ],
  "AWS_S3_ENDPOINT_PATHSTYLE" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "Should path-style requests be sent to the upload endpoint?",
      "group" => "File Storage",
      "description" => "This should be disabled for almost all providers",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Disabled",
    "envFallback" => "CONFIG_AWS_S3_ENDPOINT_PATHSTYLE",
  ],

  "AWS_S3_REGION" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "us-east-1";
      },
      "name" => "AWS S3 Bucket Region",
      "group" => "File Storage",
      "description" => "The AWS S3 bucket region.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "us-east-1",
    "envFallback" => "CONFIG_AWS_S3_REGION",
  ],
  "AWS_CLOUDFRONT_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Disabled";
      },
      "name" => "AWS CloudFront Enabled",
      "group" => "File Storage",
      "description" => "Whether AWS CloudFront is enabled.",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Disabled",
    "envFallback" => false,
  ],

  "AWS_CLOUDFRONT_PRIVATEKEY" => [
    "form" => [
      "type" => "secret",
      "default" => function () {
        return null;
      },
      "name" => "AWS CloudFront Private Key",
      "group" => "File Storage",
      "description" => "The AWS CloudFront private key.",
      "required" => false,
      "maxlength" => 2000,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => str_replace('\n', "\n", str_replace('"', '', $value)), "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AWS_CLOUDFRONT_KEYPAIRID" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS CloudFront Key Pair ID",
      "group" => "File Storage",
      "description" => "The AWS CloudFront key pair ID.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => false,
  ],

  "AWS_CLOUDFRONT_ENDPOINT" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "AWS S3 CDN Endpoint",
      "group" => "File Storage",
      "description" => "The AWS S3 CDN endpoint. This is the URL that users will access the files from: it may be cloudfront, or it may be s3/an alternative.",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_AWS_CLOUDFRONT_ENDPOINT",
  ],

  "CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return null;
      },
      "name" => "Cloudflare Image Transformation Domain",
      "group" => "File Storage",
      "description" => "The domain for Cloudflare Image Transformations, used to optimise image delivery. When set, image file URLs will be routed through Cloudflare. For example: https://cdn.yourdomain.com",
      "required" => false,
      "maxlength" => 255,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        if ($value === null) {
          return ["valid" => true, "value" => null, "error" => ''];
        }

        $value = trim($value);

        if ($value === '') {
          return ["valid" => true, "value" => '', "error" => ''];
        }

        if (!filter_var($value, FILTER_VALIDATE_URL)) {
          return ["valid" => false, "value" => $value, "error" => 'Please enter a valid URL including http:// or https://'];
        }

        $parsedUrl = parse_url($value);

        if (
          $parsedUrl === false ||
          !isset($parsedUrl['scheme']) ||
          !isset($parsedUrl['host']) ||
          isset($parsedUrl['query']) ||
          isset($parsedUrl['fragment']) ||
          isset($parsedUrl['user']) ||
          isset($parsedUrl['pass']) ||
          (isset($parsedUrl['path']) && $parsedUrl['path'] !== '/')
        ) {
          return ["valid" => false, "value" => $value, "error" => 'Please enter only the domain URL, for example https://cdn.yourdomain.com'];
        }
        return ["valid" => true, "value" => rtrim($value, '/'), "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => false,
    "envFallback" => "CONFIG_CLOUDFLARE_IMAGE_TRANSFORM_DOMAIN",
  ],

  "NEW_INSTANCE_ENABLED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Enabled";
      },
      "name" => "Allow all users to create new instances",
      "group" => "Businesses",
      "description" => "Controls whether users are allowed to create new instances themselves, or whether this must be done by an administrator. ",
      "required" => false,
      "maxlength" => 8,
      "minlength" => 7,
      "options" => ["Enabled", "Disabled"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => false,
    "default" => "Enabled",
    "envFallback" => false,
  ],
  "NEW_INSTANCE_SUSPENDED" => [
    "form" => [
      "type" => "select",
      "default" => function () {
        return "Do not suspend";
      },
      "name" => "Suspend new instances by default",
      "group" => "Businesses",
      "description" => "When a new instance is created, whether it should be suspended by default. This can be used to prevent new instances from being created until they have been reviewed by a server administrator",
      "required" => false,
      "maxlength" => 20,
      "minlength" => 1,
      "options" => ["Do not suspend", "Suspended"],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => in_array($value, $options), "value" => $value, "error" => in_array($value, $options) ? '' : "Invalid option selected"];
      }
    ],
    "specialRequest" => true,
    "default" => "Do not suspend",
    "envFallback" => false,
  ],
  "NEW_INSTANCE_SUSPENDED_REASON" => [
    "form" => [
      "type" => "text",
      "default" => function () {
        return "until a server administrator has approved it.";
      },
      "name" => "Suspension reason for new instances",
      "group" => "Businesses",
      "description" => "When a new instance is suspended using the option above, what reason should be given to the user? This can be used to explain why their instance is suspended, and what they need to do to get it unsuspended.",
      "required" => false,
      "maxlength" => 180,
      "minlength" => 0,
      "options" => [],
      "verifyMatch" => function ($value, $options) {
        return ["valid" => true, "value" => $value, "error" => ''];
      }
    ],
    "specialRequest" => true,
    "default" => "",
    "envFallback" => false,
  ],
];
