<?php

namespace Modules\Servers\Linode\Tests;

use App\Models\Service;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Modules\Servers\Linode\LinodeModule;
use PHPUnit\Framework\TestCase;

/**
 * The data-loss acknowledgement guards, without a database. The posted flag
 * parser and the stored-consent gate must both fail closed before a provider
 * call can be authorized.
 */
class LinodeLossGuardTest extends TestCase
{
    private ?Container $previousContainer = null;

    private LinodeModule $module;

    protected function setUp(): void
    {
        parent::setUp();

        $this->previousContainer = Container::getInstance();
        $this->module = new LinodeModule();
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);

        parent::tearDown();
    }

    public function test_the_array_acknowledgement_requires_an_affirmative_scalar_for_each_loss(): void
    {
        $invalid = ['false', 'no', 'off', '0', 0, false, '', ['1'], []];

        foreach ($invalid as $value) {
            $this->bindRequest(['linode_confirm_loss' => ['backups' => $value]]);
            $this->assertFalse(
                $this->lossConfirmed(['backups' => true]),
                'Accepted '.json_encode($value).' as backup-loss consent.'
            );
        }

        foreach (['1', 1, true, 'true', 'on', 'yes'] as $value) {
            $this->bindRequest(['linode_confirm_loss' => ['backups' => $value]]);
            $this->assertTrue(
                $this->lossConfirmed(['backups' => true]),
                'Rejected affirmative value '.json_encode($value).'.'
            );
        }

        // A missing key is not consent, and one good flag cannot cover the
        // other loss.
        $this->bindRequest(['linode_confirm_loss' => []]);
        $this->assertFalse($this->lossConfirmed(['backups' => true]));

        $this->bindRequest(['linode_confirm_loss' => ['private_ipv4' => '1']]);
        $this->assertFalse($this->lossConfirmed(['backups' => true]));

        $this->bindRequest(['linode_confirm_loss' => ['backups' => '1', 'private_ipv4' => 'false']]);
        $this->assertFalse($this->lossConfirmed(['backups' => true, 'private_ipv4' => true]));

        $this->bindRequest(['linode_confirm_loss' => ['backups' => '1', 'private_ipv4' => '1']]);
        $this->assertTrue($this->lossConfirmed(['backups' => true, 'private_ipv4' => true]));
    }

    public function test_the_scalar_acknowledgement_keeps_its_affirmative_values(): void
    {
        foreach (['1', 1, true, 'true', 'on', 'yes'] as $value) {
            $this->bindRequest(['linode_confirm_loss' => $value]);
            $this->assertTrue($this->lossConfirmed(['backups' => true]), 'Rejected '.json_encode($value).'.');
        }

        foreach (['false', 'no', 'off', '0', 0, false, '', null, [], ['1']] as $value) {
            $this->bindRequest(['linode_confirm_loss' => $value]);
            $this->assertFalse($this->lossConfirmed(['backups' => true]), 'Accepted '.json_encode($value).'.');
        }
    }

    public function test_a_stored_consent_without_a_positive_matching_product_is_ignored(): void
    {
        $cases = [
            'a missing product_id' => ['backups' => true, 'private_ipv4' => false],
            'a zero product_id' => ['backups' => true, 'private_ipv4' => false, 'product_id' => 0],
            'a negative product_id' => ['backups' => true, 'private_ipv4' => false, 'product_id' => -5],
            'an array product_id' => ['backups' => true, 'private_ipv4' => false, 'product_id' => [7]],
        ];

        foreach ($cases as $label => $consent) {
            $this->assertSame(
                [],
                $this->storedLossConsent($this->serviceWithConsent($consent), ['id' => 7]),
                'Accepted a stored consent with '.$label.'.'
            );
        }

        $consent = ['backups' => true, 'private_ipv4' => false, 'product_id' => 7];

        $this->assertSame([], $this->storedLossConsent($this->serviceWithConsent($consent), []));
        $this->assertSame([], $this->storedLossConsent($this->serviceWithConsent($consent), ['id' => 0]));
        $this->assertSame([], $this->storedLossConsent($this->serviceWithConsent($consent), ['id' => 8]));
    }

    public function test_malformed_stored_consent_flags_are_ignored(): void
    {
        foreach (['false', 'no', '1', 1, [1], null] as $flag) {
            $consent = [
                'backups' => $flag,
                'private_ipv4' => false,
                'product_id' => 7,
                'at' => 1,
            ];

            $this->assertSame(
                [],
                $this->storedLossConsent($this->serviceWithConsent($consent), ['id' => 7]),
                'Accepted malformed flag '.json_encode($flag).'.'
            );
        }

        $this->assertSame([], $this->storedLossConsent(
            $this->serviceWithConsent(['product_id' => 7]),
            ['id' => 7]
        ));
    }

    private function lossConfirmed(array $losses): bool
    {
        $method = new \ReflectionMethod(LinodeModule::class, 'lossConfirmed');

        return (bool) $method->invoke($this->module, $losses);
    }

    private function storedLossConsent(Service $service, array $newPackage): array
    {
        $method = new \ReflectionMethod(LinodeModule::class, 'storedLossConsent');

        return (array) $method->invoke($this->module, $service, $newPackage);
    }

    private function serviceWithConsent(array $consent): Service
    {
        $service = new Service();
        $service->module_data = ['linode_loss_consent' => $consent];

        return $service;
    }

    private function bindRequest(array $input): void
    {
        $container = new Container();
        $container->instance('request', Request::create('/', 'POST', $input));
        Container::setInstance($container);
    }
}
