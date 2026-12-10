<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

use Codeception\Test\Unit;
use educalliance\umvc\App;
use educalliance\umvc\Controller;
use educalliance\umvc\Form;
use educalliance\umvc\HTTP;

class CsrfTestController extends Controller
{
    public function actionSave(): string
    {
        return 'saved';
    }
}

class CsrfTest extends Unit
{
    protected UnitTester $tester;
    private array $saved = [];

    protected function _before()
    {
        $this->saved = [
            'session' => $_SESSION ?? null,
            'post' => $_POST,
            'server' => $_SERVER,
            'csrf' => App::$app->csrfValidation,
        ];
        $_SESSION = [];
        $_POST = [];
        unset($_SERVER['HTTP_X_CSRF_TOKEN']);
    }

    protected function _after()
    {
        $_SESSION = $this->saved['session'];
        $_POST = $this->saved['post'];
        $_SERVER = $this->saved['server'];
        App::$app->csrfValidation = $this->saved['csrf'];
    }

    private function runSave(string $method): int|string
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $controller = new CsrfTestController(['app' => App::$app, 'path' => ['save'], 'query' => []]);
        return $controller->go();
    }

    public function testToken()
    {
        $token = App::$app->getCsrfToken();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        $this->assertEquals($token, App::$app->getCsrfToken(), 'Token must be stable within the session');
        $this->assertStringContainsString('value="' . $token . '"', (new Form())->csrfField());
        $this->assertStringContainsString('content="' . $token . '"', App::$app->csrfMetaTag());
    }

    public function testValidate()
    {
        $this->assertFalse(App::$app->validateCsrfToken(), 'No session token, no request token');
        $token = App::$app->getCsrfToken();
        $this->assertFalse(App::$app->validateCsrfToken(), 'Missing request token');
        $_POST['_csrf'] = 'x' . $token;
        $this->assertFalse(App::$app->validateCsrfToken(), 'Wrong token');
        $_POST['_csrf'] = [$token];
        $this->assertFalse(App::$app->validateCsrfToken(), 'Array token');
        $_POST['_csrf'] = $token;
        $this->assertTrue(App::$app->validateCsrfToken());
        $_POST = [];
        $_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
        $this->assertTrue(App::$app->validateCsrfToken(), 'Token in header');
    }

    public function testControllerDisabledByDefault()
    {
        App::$app->csrfValidation = false;
        $this->assertEquals('saved', $this->runSave('POST'));
    }

    public function testControllerRejectsPostWithoutToken()
    {
        App::$app->csrfValidation = true;
        App::$app->getCsrfToken();
        $this->tester->expectThrowable(new Exception('Invalid or missing CSRF token', HTTP::HTTP_BAD_REQUEST),
            fn() => $this->runSave('POST'));
    }

    public function testControllerAcceptsValidTokenAndSafeMethod()
    {
        App::$app->csrfValidation = true;
        $this->assertEquals('saved', $this->runSave('GET'));
        $_POST['_csrf'] = App::$app->getCsrfToken();
        $this->assertEquals('saved', $this->runSave('POST'));
    }
}
