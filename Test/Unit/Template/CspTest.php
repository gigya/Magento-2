<?php

namespace Gigya\GigyaIM\Test\Unit\Template;

use Gigya\GigyaIM\Block\Account\Dashboard\GigyaInfo;
use Gigya\GigyaIM\Block\Form\GigyaLogin;
use Gigya\GigyaIM\Block\Form\GigyaRegister;
use Gigya\GigyaIM\Block\GigyaScript;
use Gigya\GigyaIM\Block\Widget\CustomScreenSet;
use Gigya\GigyaIM\Helper\GigyaScriptHelper;
use Gigya\GigyaIM\Model\Config;
use Magento\Csp\Helper\CspNonceProvider;
use Magento\Csp\Helper\InlineUtil;
use Magento\Csp\Model\Collector\Config\FetchPolicyReader;
use Magento\Csp\Model\Collector\Config\PolicyReaderPool;
use Magento\Csp\Model\Collector\ConfigCollector;
use Magento\Csp\Model\Collector\DynamicCollector;
use Magento\Csp\Model\Collector\FetchPolicyMerger;
use Magento\Customer\Model\Url as CustomerUrl;
use Magento\Framework\App\ObjectManager as AppObjectManager;
use Magento\Framework\Translate\InlineInterface;
use Magento\Framework\ZendEscaper;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\State;
use Magento\Framework\Escaper;
use Magento\Framework\Math\Random;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Serialize\Serializer\Json;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\Template\Context;
use Magento\Framework\View\Helper\SecureHtmlRender\HtmlRenderer;
use Magento\Framework\View\Helper\SecureHtmlRenderer;
use Magento\Framework\View\LayoutInterface;
use Magento\Framework\View\TemplateEngine\Php;
use Magento\Store\Model\StoreManagerInterface;
use ReflectionProperty;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CspTest extends TestCase
{
    /** @var DynamicCollector */
    private DynamicCollector $collector;
    /** @var SecureHtmlRenderer */
    private SecureHtmlRenderer $renderer;
    /** @var Php */
    private Php $engine;
    /** @var Config */
    private Config $config;
    /** @var Context */
    private Context $context;

    /** @var ObjectManagerInterface|null */
    private ?ObjectManagerInterface $originalObjectManager;

    protected function setUp(): void
    {
        $this->originalObjectManager = (new ReflectionProperty(AppObjectManager::class, '_instance'))->getValue();
        $translate = $this->createStub(InlineInterface::class);
        $objectManager = $this->createStub(ObjectManagerInterface::class);
        $objectManager->method('get')->willReturnMap([
            [InlineInterface::class, $translate],
            [ZendEscaper::class, new ZendEscaper()]
        ]);
        AppObjectManager::setInstance($objectManager);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static function ($path) {
            $values = [
                'csp/policies/storefront' => ['scripts' => ['policy_id' => 'script-src', 'inline' => 0]],
                'gigya_section/general/enable_gigya' => 1,
                'gigya_section/general/api_key' => 'test-api-key',
                'gigya_section/general/language' => 'en',
                Config::XML_PATH_SESSION_MODE => 0,
                Config::XML_PATH_SESSION_EXPIRATION => 3600,
                Config::XML_PATH_REMEMBER_MODE => 0,
                Config::XML_PATH_REMEMBER_EXPIRATION => 7200,
                Config::XML_PATH_LOGIN_DESKTOP_SCREENSET_ID => 'Test-RegistrationLogin',
                Config::XML_PATH_LOGIN_MOBILE_SCREENSET_ID => 'Test-MobileLogin',
                Config::XML_PATH_PROFILE_DESKTOP_SCREENSET_ID => 'Test-Profile',
                Config::XML_PATH_PROFILE_MOBILE_SCREENSET_ID => 'Test-MobileProfile',
                Config::XML_PATH_PROFILE_CUSTOM_SCREENSETS => json_encode([[
                    'desktop_screen' => 'Test-Custom',
                    'mobile_screen' => 'Test-MobileCustom',
                    'is_syncable' => 1
                ]])
            ];
            return $values[$path] ?? null;
        });
        $state = $this->createStub(State::class);
        $state->method('getAreaCode')->willReturn('frontend');
        $request = $this->createStub(Http::class);
        $request->method('getParam')->willReturn('referer');
        $configCollector = new ConfigCollector(
            $scope,
            new PolicyReaderPool([new FetchPolicyReader()]),
            $state,
            $this->createStub(StoreManagerInterface::class),
            $request
        );
        self::assertFalse($configCollector->collect()[0]->isInlineAllowed());
        $this->collector = new DynamicCollector(new FetchPolicyMerger());
        $htmlRenderer = new HtmlRenderer(new Escaper());
        $random = new Random();
        $inline = new InlineUtil(
            $this->collector,
            false,
            $htmlRenderer,
            $configCollector,
            new CspNonceProvider($random, $this->collector)
        );
        $this->renderer = new SecureHtmlRenderer($htmlRenderer, $random, [$inline]);
        $this->engine = new Php($this->createStub(ObjectManagerInterface::class), [
            'secureRenderer' => $this->renderer
        ]);
        $url = $this->createStub(UrlInterface::class);
        $url->method('getUrl')->willReturnCallback(static function ($route) {
            return 'https://example.test/' . $route;
        });
        $layout = $this->createStub(LayoutInterface::class);
        $layout->method('getBlock')->willReturn(false);
        $layout->method('getChildNames')->willReturn([]);
        $this->context = $this->createStub(Context::class);
        $this->context->method('getScopeConfig')->willReturn($scope);
        $this->context->method('getUrlBuilder')->willReturn($url);
        $this->context->method('getLayout')->willReturn($layout);
        $this->context->method('getRequest')->willReturn($request);
        $this->config = (new ObjectManager($this))->getObject(Config::class, ['scopeConfig' => $scope]);
    }

    protected function tearDown(): void
    {
        (new ReflectionProperty(AppObjectManager::class, '_instance'))->setValue(null, $this->originalObjectManager);
    }

    public function testRendererAuthorizesOnlyRenderedScripts(): void
    {
        $html = $this->renderer->renderTag('script', [], 'window.control = true;', false);
        $this->assertAuthorized($html, 1);
        self::assertStringNotContainsString('unsafe-inline', $this->collector->collect()[0]->getValue());
    }

    public function testGlobalInitialization(): void
    {
        $helper = $this->createStub(GigyaScriptHelper::class);
        $helper->method('getGigyaScriptDomain')->willReturn('cdn.example.test');
        $html = $this->render(GigyaScript::class, 'gigya_script.phtml', [], ['scriptHelper' => $helper]);
        self::assertStringContainsString('var gigya_enabled = true;', $html);
        self::assertStringContainsString('https://example.test/gigya_raas/raas/state', $html);
        self::assertStringContainsString('sessionExpiration: 3600', $html);
        self::assertStringContainsString('rememberSessionExpiration: 7200', $html);
        self::assertStringContainsString('"test-api-key"', $html);
        self::assertStringContainsString('"en"', $html);
        self::assertStringContainsString('"cdn.example.test"', $html);
        self::assertLessThan(strpos($html, 'require(['), strpos($html, 'var login_state_url'));
        $this->assertAuthorized($html, 2);
    }

    public function testEmbeddedLogin(): void
    {
        $this->checkLogin('embed');
    }

    public function testPopupLogin(): void
    {
        $this->checkLogin('popup');
    }

    private function checkLogin(string $display): void
    {
        $html = $this->render(GigyaLogin::class, 'gigya_login.phtml', ['display' => $display]);
        self::assertStringContainsString('var ' . $display . 'LoginScreenSetParams', $html);
        self::assertStringContainsString('"Test-RegistrationLogin"', $html);
        self::assertStringContainsString('"Test-MobileLogin"', $html);
        self::assertStringContainsString('"gigya-login-' . $display . '"', $html);
        self::assertSame($display === 'embed', strpos($html, 'window.gigyaInit.push(') !== false);
        $this->assertAuthorized($html, 1);
    }

    public function testRegistration(): void
    {
        $html = $this->render(GigyaRegister::class, 'gigya_register.phtml');
        self::assertStringContainsString('"Test-RegistrationLogin"', $html);
        self::assertStringContainsString('"Test-MobileLogin"', $html);
        self::assertStringContainsString('window.gigyaInit.push(raasRegisterScreen)', $html);
        $this->assertAuthorized($html, 1);
    }

    public function testDashboard(): void
    {
        $html = $this->render(GigyaInfo::class, 'account/dashboard/gigya_info.phtml');
        self::assertStringContainsString('"Test-Profile"', $html);
        self::assertStringContainsString('"Test-MobileProfile"', $html);
        self::assertStringContainsString('m.Functions.gigyaAjaxUpdateProfile(eventObj)', $html);
        $this->assertAuthorized($html, 1);
    }

    public function testEmbeddedCustomScreenSet(): void
    {
        $this->checkCustomScreenSet('embed');
    }

    public function testPopupCustomScreenSet(): void
    {
        $this->checkCustomScreenSet('popup');
    }

    private function checkCustomScreenSet(string $display): void
    {
        $html = $this->render(CustomScreenSet::class, 'gigya_custom_screenset.phtml', [
            'display' => $display,
            'element_id' => 'custom',
            'desktop' => 'Test-Custom',
            'link_text' => 'Edit profile',
            'link_class' => 'edit-profile'
        ], ['config' => $this->config, 'serializer' => new Json()]);
        self::assertStringContainsString('"Test-Custom"', $html);
        self::assertStringContainsString('"Test-MobileCustom"', $html);
        self::assertStringContainsString('"gigya-screenset-custom-' . $display . '"', $html);
        self::assertStringContainsString('m.Functions.gigyaAjaxUpdateProfile(eventObj)', $html);
        if ($display === 'popup') {
            self::assertLessThan(strpos($html, 'require('), strpos($html, 'window.gigyaInit.push('));
            self::assertStringContainsString("title: 'Edit profile'", $html);
        }
        $this->assertAuthorized($html, $display === 'popup' ? 2 : 1);
    }

    private function render(string $class, string $template, array $data = [], array $arguments = []): string
    {
        $block = $this->createBlock($class, $data, $arguments);
        return $this->engine->render($block, dirname(__DIR__, 3) . '/view/frontend/templates/' . $template);
    }

    private function createBlock(string $class, array $data = [], array $arguments = [], array $methods = [])
    {
        $customerUrl = $this->createStub(CustomerUrl::class);
        $customerUrl->method('getLoginPostUrl')->willReturn('https://example.test/customer/account/loginPost');
        $helper = new ObjectManager($this);
        $arguments = array_merge([
            'customerUrl' => $customerUrl,
            'context' => $this->context,
            'configModel' => $this->config,
            'data' => $data
        ], $arguments);
        if (!$methods) {
            return $helper->getObject($class, $arguments);
        }
        return $this->getMockBuilder($class)
            ->setConstructorArgs($helper->getConstructArguments($class, $arguments))
            ->onlyMethods($methods)
            ->getMock();
    }

    public static function exceptionTemplates(): array
    {
        return [
            'global URLs' => [GigyaScript::class, 'gigya_script.phtml', 'getMagentoLoginStateUrl'],
            'global loader' => [GigyaScript::class, 'gigya_script.phtml', 'getUserSessionLifetime'],
            'login' => [GigyaLogin::class, 'gigya_login.phtml', 'getLoginDesktopScreensetId'],
            'registration' => [GigyaRegister::class, 'gigya_register.phtml', 'getLoginDesktopScreensetId'],
            'dashboard' => [GigyaInfo::class, 'account/dashboard/gigya_info.phtml', 'getProfileDesktopScreensetId'],
            'custom initialization' => [CustomScreenSet::class, 'gigya_custom_screenset.phtml', 'getScreenSetConfig'],
            'custom modal' => [CustomScreenSet::class, 'gigya_custom_screenset.phtml', 'getData']
        ];
    }

    /**
     * @dataProvider exceptionTemplates
     */
    public function testRenderingExceptionPreservesBufferDepth(string $class, string $template, string $method): void
    {
        $helper = $this->createStub(GigyaScriptHelper::class);
        $helper->method('getGigyaScriptDomain')->willReturn(false);
        $data = [
            'display' => 'popup',
            'element_id' => 'custom',
            'desktop' => 'Test-Custom',
            'link_text' => 'Edit profile',
            'link_class' => 'edit-profile'
        ];
        $block = $this->createBlock($class, $data, [
            'scriptHelper' => $helper,
            'config' => $this->config,
            'serializer' => new Json()
        ], [$method]);
        if ($method === 'getScreenSetConfig') {
            $value = new class {
                public function __toString(): string
                {
                    throw new RuntimeException('Template fixture error');
                }
            };
            $block->method($method)->willReturn(['desktop_screen' => $value]);
        } elseif ($method === 'getData') {
            $calls = 0;
            $callback = static function ($key = '', $index = null) use ($data, &$calls) {
                if ($key === 'link_text' && ++$calls === 3) {
                    throw new RuntimeException('Template fixture error');
                }
                return $data[$key] ?? null;
            };
            $block->method($method)->willReturnCallback($callback);
        } else {
            $block->method($method)->willThrowException(new RuntimeException('Template fixture error'));
        }
        $depth = ob_get_level();
        $exception = null;
        try {
            $this->engine->render($block, dirname(__DIR__, 3) . '/view/frontend/templates/' . $template);
        } catch (RuntimeException $error) {
            $exception = $error;
        } finally {
            $actualDepth = ob_get_level();
            while (ob_get_level() > $depth) {
                ob_end_clean();
            }
        }
        self::assertInstanceOf(RuntimeException::class, $exception);
        self::assertSame('Template fixture error', $exception->getMessage());
        self::assertSame($depth, $actualDepth, 'Template exception leaked an output buffer');
    }

    private function assertAuthorized(string $html, int $count): void
    {
        preg_match_all('/<script\b([^>]*)>(.*?)<\/script>/s', $html, $scripts, PREG_SET_ORDER);
        self::assertCount($count, $scripts);
        foreach ($scripts as $script) {
            $authorized = false;
            foreach ($this->collector->collect() as $policy) {
                self::assertFalse($policy->isInlineAllowed());
                $hash = base64_encode(hash('sha256', $script[2], true));
                $authorized = $authorized || isset($policy->getHashes()[$hash]);
                if (preg_match('/nonce="([^"]+)"/', $script[1], $nonce)) {
                    $value = base64_decode(html_entity_decode($nonce[1], ENT_QUOTES));
                    $authorized = $authorized || in_array($value, $policy->getNonceValues(), true);
                }
            }
            self::assertTrue($authorized, 'Inline script has no registered CSP hash or nonce');
        }
    }
}
