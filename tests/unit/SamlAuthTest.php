<?php

use educalliance\umvc\SamlAuth;

/**
 * Tests the SimpleSAMLphp 2.x related static helpers of SamlAuth.
 * Requires the SIMPLESAMLPHP_CONFIG_DIR environment (set in the test docker stack).
 */
class SamlAuthTest extends \Codeception\Test\Unit
{
    /**
     * @var \UnitTester
     */
    protected $tester;

    public function testTranslateAttributeName()
    {
        if (!getenv('SIMPLESAMLPHP_CONFIG_DIR')) {
            $this->markTestSkipped('SIMPLESAMLPHP_CONFIG_DIR is not set');
        }
        $this->assertEquals('Állandó azonosító a saját intézményben', SamlAuth::translateAttributeName('eduPersonPrincipalName', 'hu'));
        // locale formats
        $this->assertEquals('E-mail', SamlAuth::translateAttributeName('mail', 'hu-HU'));
        $this->assertEquals('E-mail', SamlAuth::translateAttributeName('mail', 'hu_HU'));
        $this->assertEquals('Mail', SamlAuth::translateAttributeName('mail', 'en'));
        // Language-specific variant
        $this->assertEquals('Diretor da organização principal', SamlAuth::translateAttributeName('eduPersonPrincipalName', 'pt_BR'));
        // Unknown attribute or language returns the original name
        $this->assertEquals('noSuchAttribute', SamlAuth::translateAttributeName('noSuchAttribute', 'hu'));
        $this->assertEquals('mail', SamlAuth::translateAttributeName('mail', 'xx'));
    }

    public function testFormatValue()
    {
        $this->assertEquals('foo', SamlAuth::formatValue('cn', 'foo'));
        $this->assertEquals('[a, k: b]', SamlAuth::formatValue('cn', ['a', 'k' => 'b']));
    }
}
