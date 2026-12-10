<?php
/** @noinspection PhpIllegalPsrClassPathInspection */

use Codeception\Test\Unit;
use educalliance\umvc\App;
use educalliance\umvc\Session;
use educalliance\umvc\UserInterface;

class CountingSession extends Session
{
    public int $regenerated = 0;

    public function regenerateId(): bool
    {
        $this->regenerated++;
        return true;
    }
}

class FixationTestUser implements UserInterface
{
    public function __construct(private readonly string $id) {}
    public function updateUser(array $attributes): mixed { return true; }
    public static function findUser(mixed $uid): ?UserInterface { return new static($uid); }
    public static function createUser(mixed $uid, array $attributes): UserInterface|null { return new static($uid); }
    public function getUserId(): mixed { return $this->id; }
}

class SessionFixationTest extends Unit
{
    private ReflectionProperty $components;
    private array $savedComponents;
    private mixed $savedSession;
    private CountingSession $session;

    protected function _before()
    {
        $this->savedSession = $_SESSION ?? null;
        $_SESSION = [];
        $this->components = new ReflectionProperty(App::class, '_components');
        $this->savedComponents = $this->components->getValue(App::$app);
        $this->session = new CountingSession();
        $this->components->setValue(App::$app, array_merge($this->savedComponents, ['session' => $this->session]));
    }

    protected function _after()
    {
        $this->components->setValue(App::$app, $this->savedComponents);
        $_SESSION = $this->savedSession;
    }

    public function testLoginRegeneratesOnlyOnUserChange()
    {
        App::$app->login(new FixationTestUser('alice'));
        $this->assertEquals(1, $this->session->regenerated, 'Anonymous -> user');
        $this->assertEquals('alice', $_SESSION['uid']);

        App::$app->login(new FixationTestUser('alice'));
        $this->assertEquals(1, $this->session->regenerated, 'Same user on the next request: no new ID');

        App::$app->login(new FixationTestUser('bob'));
        $this->assertEquals(2, $this->session->regenerated, 'User change');

        App::$app->login(null);
        $this->assertEquals(3, $this->session->regenerated, 'User -> anonymous');
    }

    public function testLogoutRegenerates()
    {
        App::$app->login(new FixationTestUser('alice'));
        App::$app->logout();
        // logout sets user to null, which regenerates the ID via login(null)
        $this->assertEquals(2, $this->session->regenerated);
        $this->assertEmpty($_SESSION);
    }

    public function testRegenerateWithoutActiveSession()
    {
        // In CLI there is no active session: must not fail
        $this->assertFalse((new Session())->regenerateId());
    }
}
