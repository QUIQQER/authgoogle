<?php

/**
 * This file contains QUI\Auth\Google\Auth
 */

namespace QUI\Auth\Google;

use QUI;
use QUI\Auth\Google\Exception as GoogleException;
use QUI\Control;
use QUI\Locale;
use QUI\Users\AbstractAuthenticator;
use QUI\Users\Auth\LoginContentSecurityPolicyProviderInterface;

use function is_string;

/**
 * Class Auth
 *
 * Authentication handler for Google authentication
 */
class Auth extends AbstractAuthenticator implements LoginContentSecurityPolicyProviderInterface
{
    /**
     * User that is to be authenticated
     */
    protected QUI\Interfaces\Users\User | null $User = null;

    /**
     * Auth Constructor.
     *
     * @param string|array<string, mixed>|integer $user - name of the user, or user id
     */
    public function __construct(mixed $user = '')
    {
        if (!empty($user) && is_string($user)) {
            try {
                $this->User = QUI::getUsers()->getUserByName($user);
            } catch (\Exception) {
                $this->User = QUI::getUsers()->getNobody();
            }
        }
    }

    public function isSecondaryAuthentication(): bool
    {
        return false;
    }

    /**
     * @param null|Locale $Locale
     * @return string
     */
    public function getTitle(null | QUI\Locale $Locale = null): string
    {
        if (is_null($Locale)) {
            $Locale = QUI::getLocale();
        }

        return $Locale->get('quiqqer/authgoogle', 'authgoogle.title');
    }

    /**
     * @param null|Locale $Locale
     * @return string
     */
    public function getDescription(null | QUI\Locale $Locale = null): string
    {
        if (is_null($Locale)) {
            $Locale = QUI::getLocale();
        }

        return $Locale->get('quiqqer/authgoogle', 'authgoogle.description');
    }

    /**
     * Authenticate the user
     *
     * @param array<string, mixed>|integer|string $authParams
     *
     * @throws QUI\Permissions\Exception|Exception|QUI\Exception
     */
    public function auth(string | array | int $authParams): bool
    {
        if (!is_array($authParams) || !isset($authParams['token'])) {
            throw new GoogleException([
                'quiqqer/authgoogle',
                'exception.auth.wrong.data'
            ], 401);
        }

        $token = $authParams['token'];

        try {
            Google::validateAccessToken($token);
        } catch (QUI\Exception) {
            throw new GoogleException([
                'quiqqer/authgoogle',
                'exception.auth.wrong.data'
            ], 401);
        }

        $connectionProfile = Google::getConnectedAccountByGoogleIdToken($token);

        if (empty($connectionProfile)) {
            /**
             * Check if a user with the Google e-mail address already exists and if so
             * automatically connect it to the QUIQQER account.
             */
            $userData = Google::getProfileData($token);
            $Users = QUI::getUsers();

            if (!empty($userData['email']) && $Users->emailExists($userData['email'])) {
                // Avoid account takeover via unverified emails.
                $cfg = QUI::getPackage('quiqqer/authgoogle')->getConfig();
                $allowUnverified = (bool)$cfg?->get('registration', 'allowUnverifiedEmailAddresses');

                if (!$allowUnverified && empty($userData['email_verified'])) {
                    throw new GoogleException([
                        'quiqqer/authgoogle',
                        'exception.auth.email_not_verified'
                    ], 1001);
                }

                try {
                    $User = $Users->getUserByMail($userData['email']);

                    Google::connectQuiqqerAccount($User->getUUID(), $token, false);
                    $connectionProfile = Google::getConnectedAccountByGoogleIdToken($token);
                } catch (\Exception $Exception) {
                    QUI\System\Log::writeException($Exception);

                    throw new GoogleException([
                        'quiqqer/authgoogle',
                        'exception.auth.no.account.connected'
                    ], 1001);
                }
            } else {
                throw new GoogleException([
                    'quiqqer/authgoogle',
                    'exception.auth.no.account.connected'
                ], 1001);
            }
        }

        // if there is no user set, Google is used as primary login
        // and Login user is the user connected to the Google profile
        // used in the login process.
        if (is_null($this->User)) {
            try {
                $this->User = QUI::getUsers()->get($connectionProfile['userId']);
            } catch (QUI\Exception) {
                throw new GoogleException([
                    'quiqqer/authgoogle',
                    'exception.auth.no.account.connected'
                ], 1001);
            }
        }

        if ($connectionProfile['userId'] !== $this->User->getUUID()) {
            throw new GoogleException([
                'quiqqer/authgoogle',
                'exception.auth.wrong.account.for.user'
            ], 401);
        }

        return true;
    }

    /**
     * Return the user object
     *
     * @return QUI\Interfaces\Users\User
     */
    public function getUser(): QUI\Interfaces\Users\User
    {
        if ($this->User === null) {
            return QUI::getUsers()->getNobody();
        }

        return $this->User;
    }

    /**
     * @return Control|null
     */
    public static function getLoginControl(): ?Control
    {
        return new QUI\Auth\Google\Controls\Login();
    }

    /**
     * @return array<string, list<string>>
     */
    public static function getLoginContentSecurityPolicySources(): array
    {
        return [
            'script-src' => ['https://accounts.google.com/gsi/client'],
            'connect-src' => ['https://accounts.google.com/gsi/'],
            'frame-src' => ['https://accounts.google.com/gsi/'],
            'style-src' => ['https://accounts.google.com/gsi/style']
        ];
    }

    /**
     * @return Control|null
     */
    public function getSettingsControl(): ?Control
    {
        return null;
    }

    /**
     * @return Control|null
     */
    public function getPasswordResetControl(): ?Control
    {
        return null;
    }

    public function getIcon(): string
    {
        return 'fa fa-google';
    }
}
