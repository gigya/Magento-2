<?php
/**
 * Gigya IM Helper
 */
namespace Gigya\GigyaIM\Helper;

use DomainException;
use Exception;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Gigya\GigyaIM\Api\GigyaAccountServiceInterface;
use Gigya\GigyaIM\Helper\CmsStarterKit\GSApiException;
use Gigya\GigyaIM\Model\Config\Source\Domain;
use Gigya\PHP\GSException;
use Gigya\PHP\SigUtils;
use Gigya\GigyaIM\Helper\CmsStarterKit\user\GigyaUser;
use Gigya\GigyaIM\Helper\CmsStarterKit\GigyaApiHelper;
use Gigya\GigyaIM\Logger\Logger as GigyaLogger;
use Gigya\GigyaIM\Model\Settings;
use Gigya\GigyaIM\Model\Config;
use Gigya\GigyaIM\Model\SettingsFactory;
use Gigya\GigyaIM\Encryption\Encryptor;
use InvalidArgumentException;
use UnexpectedValueException;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\ObjectManager;
use Magento\Store\Model\ScopeInterface;
use Magento\Framework\App\Helper\AbstractHelper;
use Magento\Framework\App\Helper\Context;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Framework\Module\Dir;

class GigyaMageHelper extends AbstractHelper
{
    const string MODULE_NAME = 'Gigya_GigyaIM';

    private string $extra_profile_fields_config = "https://s3.amazonaws.com/gigya-cms-configs/extraProfileFieldsMap.json";
    private mixed $apiKey;
    private string $apiDomain;
    private string $authMode;
    private string $appKey;
    private $keyFileLocation;
    private $debug;

    private string $privateKey;
    private string $appSecret;

    /** @var GigyaApiHelper|null */
    protected GigyaApiHelper|null $gigyaApiHelper = null;
    protected mixed $configSettings;
    protected ModuleListInterface $_moduleList;
    protected Config $configModel;
    protected CookieManagerInterface $cookieManager;

    public GigyaLogger $logger;

    protected SigUtils $sigUtils;

    /**
     * @var Encryptor
     */
    protected Encryptor $encryptor;
    protected Dir $dir;

    const string CHARS_PASSWORD_LOWERS = 'abcdefghjkmnpqrstuvwxyz';
    const string CHARS_PASSWORD_UPPERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
    const string CHARS_PASSWORD_DIGITS = '23456789';
    const string CHARS_PASSWORD_SPECIALS = '!$*-.=?@_';

    /**
     * GigyaMageHelper constructor.
     *
     * @param Context $context
     * @param GigyaLogger $logger
     * @param ModuleListInterface $moduleList
     * @param Config $configModel
     * @param CookieManagerInterface $cookieManager
     * @param SigUtils $sigUtils
     * @param Encryptor $encryptor
     * @param Dir $dir
     * @throws Exception
     */
    public function __construct(
        Context $context,
        GigyaLogger $logger,
        ModuleListInterface $moduleList,
        Config $configModel,
        CookieManagerInterface $cookieManager,
        SigUtils $sigUtils,
        Encryptor $encryptor,
        Dir $dir
    ) {
        parent::__construct($context);

        $this->configSettings = $context->getScopeConfig()->getValue('gigya_section/general', 'website');
        $this->logger = $logger;
        $this->configModel = $configModel;
        $this->scopeConfig = $context->getScopeConfig();
        $this->_moduleList = $moduleList;
        $this->cookieManager = $cookieManager;
        $this->sigUtils = $sigUtils;
        $this->encryptor = $encryptor;
        $this->dir = $dir;

        $this->setGigyaSettings();
    }

    /**
     * Retrieve the application secret
     *
     * @return string
     */
    public function getAppSecret(): string
    {
        return (string)$this->appSecret;
    }

    /**
     * Retrieve the application private key
     *
     * @return string
     */
    public function getPrivateKey(): string
    {
        return (string)$this->privateKey ?? '';
    }

    /**
     * @return mixed
     */
    public function getApiKey(): mixed
    {
        return $this->apiKey;
    }

    /**
     * @param mixed $apiKey
     */
    public function setApiKey($apiKey): void
    {
        $this->apiKey = $apiKey;
    }

    /**
     * @param string $privateKey
     */
    public function setPrivateKey(string $privateKey): void
    {
        $this->privateKey = $privateKey;
    }

    /**
     * @param mixed $appSecret
     */
    public function setAppSecret(mixed $appSecret): void
    {
        $this->appSecret = $appSecret;
    }

    /**
     * @return string
     */
    public function getApiDomain(): string
    {
        return (string)$this->apiDomain;
    }

    /**
     * @param mixed $apiDomain
     */
    public function setApiDomain(mixed $apiDomain): void
    {
        $this->apiDomain = $apiDomain;
    }

    /**
     * @return string
     */
    public function getAppKey(): string
    {
        return $this->appKey;
    }

    /**
     * @return string
     */
    public function getAuthMode(): string
    {
        return $this->authMode ?? 'user_secret';
    }

    /**
     * @param mixed $appKey
     */
    public function setAppKey($appKey): void
    {
        $this->appKey = $appKey;
    }

    /**
     * Return the max number of attempt of automatic Gigya update retry.
     *
     * Configuration in BO.
     *
     * @return int
     */
    public function getMaxRetryCountForGigyaUpdate(): int
    {
        return (int)$this->scopeConfig->getValue('gigya_advanced/synchro/gigya_update_max_retry');
    }

    /**
     * Gigya's settings are set in Stores->configuration->Gigya Identity management
     *
     * @param string $scopeType
     * @param        $scopeCode
     * @param        $settings
     *
     * @throws Exception
     */
    public function setGigyaSettings(
        $scopeType = ScopeInterface::SCOPE_WEBSITE,
        $scopeCode = null,
        $settings = null
    ): void
    {
        $savedSettings = $this->configModel->getGigyaGeneralConfig($scopeType, $scopeCode);

        if (is_array($settings) == false) {
            $settings = $savedSettings;
        } else {
            $settings = array_merge($savedSettings, $settings);
        }

        /* Initializes an empty settings array if the settings have not been set */
        $availableSettings = [
            'api_key',
            'app_secret',
            'domain',
            'data_center_host',
            'app_key',
            'key_file_location',
            'enable_gigya',
        ];
        $settingsInitial   = array_fill_keys($availableSettings, '');
        $settings          = array_merge($settingsInitial, $settings);
        $keyFileLocation   = empty($settings['key_file_location']) ? null : $settings['key_file_location'];

        $this->encryptor->initEncryptor($scopeType, $scopeCode, $keyFileLocation);

        if ($settings['domain'] == Domain::OTHER) {
            $this->apiDomain = $settings['data_center_host'];
        } else {
            $this->apiDomain = $settings['domain'];
        }

        $this->apiKey    = $settings['api_key'];
        $this->appKey    = $settings['app_key'];
        $this->authMode  = ($settings['authentication_mode']) ?? 'user_secret';
        if ($this->getAuthMode() === 'user_rsa') {
            $this->setPrivateKey((isset($settings['rsa_private_key_decrypted']) && $settings['rsa_private_key_decrypted'] === true) ?
                $settings['rsa_private_key'] : $this->encryptor->decrypt($settings['rsa_private_key']));
        } else {
            $this->setAppSecret((isset($settings['app_secret_decrypted']) && $settings['app_secret_decrypted'] === true) ?
                $settings['app_secret'] : $this->encryptor->decrypt($settings['app_secret']));
        }

        $this->gigyaApiHelper = null;
    }

    /**
     * @return GigyaApiHelper|false
     */
    public function getGigyaApiHelper(): GigyaApiHelper|false
    {
        if ($this->gigyaApiHelper == null) {
            try {
                $authKey = ($this->authMode == 'user_rsa') ? $this->getPrivateKey() : $this->getAppSecret();
                $this->gigyaApiHelper = new GigyaApiHelper($this->apiKey, $this->appKey, $authKey, $this->apiDomain, $this->dir, $this->authMode);
            } catch (Exception $e) {
                return false;
            }
        }

        return $this->gigyaApiHelper;
    }

    /**
     * CMS+Gigya environment params to send with Gigya API request
     * @return array CMS+Gigya environment params tro send with Gigya API request
     */
    protected function createEnvironmentParam(): array
    {
        // get Magento version
        $objectManager = ObjectManager::getInstance();
        $productMetadata = $objectManager->get('Magento\Framework\App\ProductMetadataInterface');
        $magento_version = $productMetadata->getVersion();

        /* get Gigya and PHP version */
        $gigya_version = $this->_moduleList->getOne(self::MODULE_NAME)['setup_version'];
        $php_version = phpversion();

        $org_params = [];
        $org_params["environment"] = "cms_version:Magento_{$magento_version},gigya_version:Gigya_module_{$gigya_version},php_version:{$php_version}";

        return $org_params;
    }

    /**
     * @param string $uid
     * @param string $signature    UIDSignature or ID Token
     * @param string $signatureTimestamp
     *
     * @return bool|GigyaUser
     *
     * @throws GSApiException
     * @throws Exception
     */
    public function validateAndFetchRaasUser($uid, $signature, $signatureTimestamp): GigyaUser|bool
    {
        $org_params = $this->createEnvironmentParam();
        $extra_profile_fields_list = $this->setExtraProfileFields();

        $gigya_api_helper = $this->getGigyaApiHelper();

        if ($this->authMode == 'user_secret') {
            $valid = $gigya_api_helper->validateUid(
                $uid,
                $signature,
                $signatureTimestamp,
                null,
                $extra_profile_fields_list,
                $org_params
            );
        } else {
            $valid = $gigya_api_helper->validateJwtAuth($uid, $signature, null, $extra_profile_fields_list, $org_params);
        }

        if (!$valid) {
            $this->logger->debug(__FUNCTION__ .
                ": Raas user validation failed. make sure to check your gigya config values. including encryption key location, and Database gigya settings");
        }

        return $valid;
    }

    /**
     * check if field mapping file exists and if extra fields map file is available.
     *  return list of extra fields to fetch from Gigya account
     * @return string $extra_fields_list
     */
    protected function setExtraProfileFields(): ?string
    {
        $extra_profile_fields_list = null;
        // if field mapping module is on, set $config_file_path
        if (null === $this->_moduleList->getOne(self::MODULE_NAME)['setup_version']) {
            return $extra_profile_fields_list;
        }
        $config_file_path = $this->configModel->getMappingFilePath();

        // if map fields file exists, read map fields file and build gigya fields array
        if (null === $config_file_path) {
            $this->logger->debug(
                "setExtraProfileFields: Mapping fields module is on but mapping fields file path is not defined.
                Define file path at: Stores:Config:Gigya:Field Mapping"
            );
            return $extra_profile_fields_list;
        }

        if (file_exists($config_file_path)) {
            $mapping_json = file_get_contents($config_file_path);
            if (false === $mapping_json) {
                $err = error_get_last();
                $errorMessage = $err['message'] ?? 'Unknown error';
                $this->logger->debug(
                    "setExtraProfileFields: Could not read mapping file at: " . $config_file_path .
                    ". error message: " . $errorMessage
                );
                return $extra_profile_fields_list;
            }

        } else {
            $this->logger->debug("setExtraProfileFields: Could not find mapping file at: {$config_file_path}");
            return $extra_profile_fields_list;
        }

        $field_map_array = json_decode($mapping_json, true);
        if (!is_array($field_map_array)) {
            $this->logger->debug(
                "setExtraProfileFields: mapping fields file could not be properly parsed."
            );
            return $extra_profile_fields_list;
        }

        // create one dimension array of gigyaName profile fields
        $profile_fields = [];
        foreach ($field_map_array as $full_field) {
            // if gigyaName contains value with profile, add the profile field to profile_fields
            if (strpos($full_field['gigyaName'], "profile") === 0) {
                $field = explode(".", $full_field['gigyaName'])[1];
                array_push($profile_fields, $field);
            }
        }
        if (count($profile_fields) === 0) {
            return $extra_profile_fields_list;
        }

        // download and create extra fields map array
        $extra_profile_fields_file = file_get_contents($this->extra_profile_fields_config);
        if (false === $extra_profile_fields_file) {
            $err = error_get_last();
            $errorMessage = $err['message'] ?? 'Unknown error';
            $this->logger->debug(
                "setExtraProfileFields: Could not read file from: "
                . $this->extra_profile_fields_config
                . " .error message: " . $errorMessage
            );
            return $extra_profile_fields_list;
        }

        $extra_profile_fields_array = json_decode($extra_profile_fields_file);
        if (!is_array($extra_profile_fields_array)) {
            $this->logger->debug(
                "setExtraProfileFields: extra profile fields file could not be properly parsed."
            );
            return $extra_profile_fields_list;
        }
        //compare arrays for matching fields to map and build extra profile fields list
        $extra_fields_match = array_intersect($extra_profile_fields_array, $profile_fields);
        if (count($extra_fields_match) > 0) {
            $extra_profile_fields_list = implode(",", $extra_fields_match);
        }

        return $extra_profile_fields_list;
    }

    /**
     * @param GigyaUser $gigya_user_account
     *
     * @return array $message (validation errors messages)
     */
    public function verifyGigyaRequiredFields($gigya_user_account): array
    {
        $message = [];
        $loginId = $gigya_user_account->getGigyaLoginId();
        if (empty($loginId)) {
            $this->logger->debug(__FUNCTION__ . "Gigya user does not have email in [loginIDs][emails] array");
            array_push($message, __('Email not supplied. please make sure that your social account provides an email, or contact our support'));
        }
        $profile = $gigya_user_account->getProfile();
        if ($profile === null || !$profile->getFirstName()) {
            $this->logger->debug(__FUNCTION__ . "Gigya Required field missing - first name. check that your gigya screenset has the correct required fields/complete registration settings.");
            array_push($message, __('Required field missing - first name'));
        }
        if ($profile === null || !$profile->getLastName()) {
            $this->logger->debug(__FUNCTION__ . "Gigya Required field missing - last name. check that your gigya screenset has the correct required fields/complete registration settings.");
            array_push($message, __('Required field missing - last name'));
        }
        return $message;
    }

    /**
     * @throws Exception
     */
    public function generatePassword($len = 8): string
    {
        $str = $this->getRandomString($len);
        return 'Gigya_' . $str;
    }

    /**
     * @param $len
     * @return mixed
     * @throws Exception
     */
    private function getRandomString($len): mixed
    {
        if ($len < 4) {
            throw new InvalidArgumentException('Length must be at least 4 to include all character types.');
        }

        $charSets = [
            self::CHARS_PASSWORD_LOWERS,
            self::CHARS_PASSWORD_UPPERS,
            self::CHARS_PASSWORD_DIGITS,
            self::CHARS_PASSWORD_SPECIALS
        ];

        $randomString = '';
        // Ensure each character type is included at least once
        foreach ($charSets as $set) {
            $randomString .= $set[random_int(0, strlen($set) - 1)];
        }

        $allCharacters = implode('', $charSets);
        for ($i = count($charSets); $i < $len; $i++) {
            $randomString .= $allCharacters[random_int(0, strlen($allCharacters) - 1)];
        }

        return str_shuffle($randomString);
    }

    /**
     * Method updateGigyaAccount
     *
     * @param string $uid  UID
     * @param array $data data
     *
     * @return void
     *
     * @throws GSApiException
     */
    public function updateGigyaAccount($uid, array $data = []): void
    {
        $this->getGigyaApiHelper()->updateGigyaAccount($uid, $data);
    }

    /**
     * Given a frontend Gigya response, retrieve all the Gigya's account data.
     *
     * @param string $loginData A json string issued from frontend Gigya forms.
     *
     * @return false|GigyaUser
     *
     * @throws GSException If the Gigya service returned an error.
     * @throws GSApiException
     */
    public function getGigyaAccountDataFromLoginData($loginData): GigyaUser|bool
    {
        $gigya_validation_o = json_decode($loginData);
        if (!empty($gigya_validation_o->errorCode)) {
            switch ($gigya_validation_o->errorCode) {
                case GigyaAccountServiceInterface::ERR_CODE_LOGIN_ID_ALREADY_EXISTS:
                    $this->logger->debug("Error while retrieving Gigya account data", [
                       'gigya_data' => $loginData,
//                       'customer_entity_id' => ($this->session->isLoggedIn()) ? $this->session->getCustomerId() : 'not logged in'
                    ]);
                    throw new GSException("Email already exists.");
                default:
                    $this->logger->debug("Error while retrieving Gigya account data", [
                       'gigya_data' => $loginData,
//                       'customer_entity_id' => ($this->session->isLoggedIn()) ? $this->session->getCustomerId() : 'not logged in'
                    ]);
                    throw new GSException(sprintf("Unable to get Gigya account data : %s / %s", $gigya_validation_o->errorCode, $gigya_validation_o->errorMessage));
            }
        }

        return $this->validateAndFetchRaasUser(
            $gigya_validation_o->UID,
            ($this->authMode == 'user_secret') ? $gigya_validation_o->UIDSignature : $gigya_validation_o->idToken,
            $gigya_validation_o->signatureTimestamp
        );
    }

    /**
     * @param $uid
     *
     * @return GigyaUser
     *
     * @throws GSApiException
     */
    public function getGigyaAccountDataFromUid($uid): GigyaUser
    {
        return $this->getGigyaApiHelper()->fetchGigyaAccount($uid);
    }

    /**
     * @return bool
     */
    public function isSessionExpirationCookieExpired(): bool
    {
        $APIKey = $this->getApiKey();
        $value = $this->cookieManager->getCookie("gltexp_" . $APIKey);
        if (!$value) {
            return true;
        }

        $expiration = $this->getVerifiedExpCookieExpiration($value);

        return ($expiration === null || $expiration < time());
    }

    protected function getVerifiedExpCookieExpiration(string $value): ?int
    {
        $loginToken = explode("|", trim((string)$this->cookieManager->getCookie("glt_" . $this->getApiKey())))[0];
        if ($loginToken === '') {
            return null;
        }

        if ($this->getAuthMode() == 'user_rsa') {
            $privateKey = openssl_pkey_get_private($this->getPrivateKey());
            if ($privateKey === false) {
                return null;
            }

            try {
                $payload = JWT::decode($value, new Key(openssl_pkey_get_details($privateKey)['key'], 'RS256'));
            } catch (UnexpectedValueException|DomainException|InvalidArgumentException $e) {
                $this->logger->debug('Invalid session expiration cookie: ' . $e->getMessage());
                return null;
            }

            if (($payload->aud ?? null) !== 'gltexp' || !hash_equals($loginToken, $payload->sub)) {
                return null;
            }

            return (int)$payload->exp;
        }

        $expiration = strstr($value, '_', true);
        if ($expiration === false) {
            return null;
        }
        $applicationKey = $this->getAppKey();
        $expectedValue = $expiration . "_" . $applicationKey . "_"
            . SigUtils::calcSignature($loginToken . "_" . $expiration . "_" . $applicationKey, $this->getAppSecret());

        return hash_equals($expectedValue, $value) ? (int)$expiration : null;
    }

    /**
     * @param int $secondsToExpiration
     */
    public function setSessionExpirationCookie($secondsToExpiration = null): void
    {
        if ($this->configModel->getSessionMode() == Config::SESSION_MODE_EXTENDED) {
            $currentTime = $_SERVER['REQUEST_TIME']; // current Unix time (number of seconds since January 1 1970 00:00:00 GMT)

            $APIKey = $this->getApiKey();
            $tokenCookieName = "glt_" . $APIKey;
            if (isset($_COOKIE[$tokenCookieName])) {
                if (null === $secondsToExpiration) {
                    $secondsToExpiration = $this->configModel->getSessionExpiration();
                }
                $cookieName = "gltexp_" . $APIKey; // define the cookie name
                $cookieValue = $this->calculateExpCookieValue($secondsToExpiration); // calculate the cookie value
                $cookiePath = "/"; // cookie's path must be base domain

                $expirationTime = (string)($currentTime + $secondsToExpiration); // expiration time in Unix time format

                setrawcookie($cookieName, $cookieValue, $expirationTime, $cookiePath);
            }
        }
    }

    public function calculateExpCookieValue($secondsToExpiration = null): string
    {
        if (null === $secondsToExpiration) {
            $secondsToExpiration = $this->configModel->getSessionExpiration();
        }

        $APIKey = $this->getApiKey();
        $tokenCookieName = "glt_" . $APIKey; /* The name of the token-cookie Gigya stores (Gigya Login Token, or GLT) */
        $tokenCookieValue = trim($_COOKIE[$tokenCookieName]);
        $loginToken = explode("|", $tokenCookieValue)[0]; /* Get the login token from the token-cookie. */
        $applicationKey = $this->getAppKey();

        if ($this->getAuthMode() == 'user_rsa') {
            $privateKey = $this->getPrivateKey();
            return $this->calculateDynamicSessionSignatureJwtSigned($loginToken, $secondsToExpiration, $applicationKey, $privateKey);
        } else {
            $secret = $this->getAppSecret();
            return $this->getDynamicSessionSignatureUserSigned($loginToken, $secondsToExpiration, $applicationKey, $secret);
        }
    }

    protected function getDynamicSessionSignatureUserSigned($glt_cookie, $timeoutInSeconds, $userKey, $secret): string
    {
        // cookie format:
        // <expiration time in unix time format>_<User Key>_BASE64(HMACSHA1(secret key, <login token>_<expiration time in unix time format>_<User Key>))
        $expirationTimeUnixMS = (SigUtils::currentTimeMillis() / 1000) + $timeoutInSeconds;
        $expirationTimeUnix = (string)floor($expirationTimeUnixMS);
        $unsignedExpString = $glt_cookie . "_" . $expirationTimeUnix . "_" . $userKey;
        $signedExpString = SigUtils::calcSignature($unsignedExpString, $secret); // sign the base string using the secret key

        return $expirationTimeUnix . "_" . $userKey . "_" . $signedExpString; // define the cookie value
    }

    protected function calculateDynamicSessionSignatureJwtSigned(string $loginToken, int $secondsToExpiration, string $applicationKey, string $privateKey): string
    {
        $expirationTimeUnixMS = (SigUtils::currentTimeMillis() / 1000) + $secondsToExpiration;
        $expirationTimeUnix   = (string)floor($expirationTimeUnixMS);

        $payload = [
            'sub' => $loginToken,
            'iat' => time(),
            'exp' => (int)$expirationTimeUnix,
            'aud' => 'gltexp',
        ];

        return JWT::encode($payload, $privateKey, 'RS256', $applicationKey);
    }

    protected function signBaseString($key, $unsignedExpString): string
    {
        $unsignedExpString = utf8_encode($unsignedExpString);
        $rawHmac = hash_hmac("sha1", utf8_encode($unsignedExpString), base64_decode($key), true);
        $signature = base64_encode($rawHmac);
        return $signature;
    }

    /**
     * @param CustomerInterface $from
     * @param CustomerInterface $to
     *
     * @return $this
     */
    public function transferAttributes(CustomerInterface $from, CustomerInterface $to): static
    {
        $ext = $from->getExtensionAttributes();

        if (null !== $ext) {
            $to->setExtensionAttributes($ext);
        }

        foreach (get_class_methods(CustomerInterface::class) as $method) {
            $match = [];

            if (preg_match('/^get(.*)/', $method, $match)
                && $method != 'getId'
                && $method != 'getExtensionAttributes'
                && $method != 'getCustomAttribute'
                && $method != 'getData'
            ) {
                $getter = $method;
                $setter = 'set' . $match[1];
                if (method_exists($to, $setter)) {
                    $to->$setter($from->$getter());
                }
            }
        }

        return $this;
    }
}
