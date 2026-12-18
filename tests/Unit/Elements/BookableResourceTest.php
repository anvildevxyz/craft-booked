<?php

namespace anvildev\booked\tests\Unit\Elements;

use anvildev\booked\elements\BookableResource;
use anvildev\booked\tests\Support\TestCase;
use PHPUnit\Framework\Attributes\BeforeClass;

/**
 * Resource element (#147, #160): static metadata, validation rules, the
 * permission key and the deletion blocker.
 *
 * Uses ReflectionClass to bypass Element::init(). The delete guard itself
 * needs the database: tests/integration-live/resource-element.php covers it.
 */
class BookableResourceTest extends TestCase
{
    #[BeforeClass]
    public static function defineCraftStub(): void
    {
        if (!class_exists('Craft', false)) {
            eval('class Craft extends \yii\BaseYii {}');
        }
    }

    private function makeResource(): BookableResource
    {
        return (new \ReflectionClass(BookableResource::class))->newInstanceWithoutConstructor();
    }

    private function callProtected(object|string $target, string $method, array $args = []): mixed
    {
        $ref = new \ReflectionMethod($target, $method);
        return $ref->invokeArgs(is_object($target) ? $target : null, $args);
    }

    public function testDefaultsToOneUnitAndNoLocation(): void
    {
        $resource = $this->makeResource();

        $this->assertSame(1, $resource->quantity);
        $this->assertNull($resource->locationId);
    }

    public function testRefHandleIsResource(): void
    {
        $this->assertSame('bookedResource', BookableResource::refHandle());
        $this->assertTrue(BookableResource::hasTitles());
        $this->assertTrue(BookableResource::hasStatuses());
    }

    public function testPermissionKeyIsManageResources(): void
    {
        $this->assertSame('booked-manageResources', $this->callProtected($this->makeResource(), 'permissionKey'));
    }

    public function testQuantityRuleRequiresAtLeastOneUnit(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/src/elements/BookableResource.php');

        $this->assertStringContainsString("[['quantity'], 'required']", $source);
        $this->assertStringContainsString("[['quantity'], 'integer', 'min' => 1]", $source);
    }

    public function testDefinesABookingsDeletionBlocker(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/src/elements/BookableResource.php');

        $this->assertStringContainsString('public static function deletionBlockers(', $source);
        $this->assertStringContainsString('ResourceBookingsBlocker', $source);
        $this->assertStringContainsString('parent::deletionBlockers(', $source, 'Keep the core relation blocker');
    }

    public function testBookingsBlockerOffersNoWayAround(): void
    {
        $source = (string)file_get_contents(dirname(__DIR__, 3) . '/src/elements/deletionblockers/ResourceBookingsBlocker.php');

        $this->assertMatchesRegularExpression('/function getActions\(\): array\s*\{\s*return \[\];/', $source);
    }

    public function testCpEditUrlPointsAtResources(): void
    {
        $resource = $this->makeResource();
        $resource->id = 42;

        $this->assertSame('booked/resources/42', $this->callProtected($resource, 'cpEditUrl'));
    }
}
