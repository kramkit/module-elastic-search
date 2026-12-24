<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Test\Unit;

use ArrayIterator;
use KramKit\ElasticSearch\Controller\Wishlist\Lists;
use KramKit\ElasticSearch\Model\Config;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Model\Config\Share;
use Magento\Customer\Model\Session;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Framework\Module\Manager;
use Magento\Store\Api\Data\StoreInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Wishlist\Helper\Data as WishlistHelper;
use Magento\Wishlist\Model\ResourceModel\Wishlist\Collection;
use Magento\Wishlist\Model\ResourceModel\Wishlist\CollectionFactory;
use Magento\Wishlist\Model\Wishlist;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once __DIR__ . '/../../Controller/Wishlist/Lists.php';
require_once __DIR__ . '/../../Model/Config.php';
require_once __DIR__ . '/../../Model/Engine/Text.php';

final class WishlistListsTest extends TestCase
{
    #[DataProvider('scenarios')]
    public function testListsArePrivateAndAccountScoped(
        array $rows,
        array $expected,
        bool $extension = true,
        bool $nativeMultiple = true,
        bool $loggedIn = true,
        mixed $formKey = 'form-key',
        int $customerWebsite = 2,
        ?int $status = null
    ): void {
        $request = $this->createMock(RequestInterface::class);
        $request->expects($extension && $nativeMultiple && $loggedIn ? self::once() : self::never())
            ->method('getParam')->with('form_key')->willReturn($formKey);
        $validator = $this->createStub(Validator::class);
        $validator->method('validate')->willReturn($formKey === 'form-key');
        $store = $this->createStub(StoreInterface::class);
        $store->method('getId')->willReturn(3);
        $store->method('getWebsiteId')->willReturn(2);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $account = $this->createStub(CustomerInterface::class);
        $account->method('getWebsiteId')->willReturn($customerWebsite);
        $customer = $this->createStub(Session::class);
        $customer->method('isLoggedIn')->willReturn($loggedIn);
        $customer->method('getCustomerId')->willReturn(5);
        $customer->method('getCustomerData')->willReturn($account);
        $sharing = $this->createStub(Share::class);
        $sharing->method('isWebsiteScope')->willReturn(true);
        $scope = $this->createMock(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturn('1');
        $scope->expects($extension ? self::once() : self::never())->method('isSetFlag')
            ->with('wishlist/general/multiple_enabled', ScopeInterface::SCOPE_STORE, 3)->willReturn($nativeMultiple);
        $wishlist = $this->createStub(WishlistHelper::class);
        $wishlist->method('isAllow')->willReturn(true);
        $modules = $this->createMock(Manager::class);
        $modules->expects(self::once())->method('isEnabled')->with('Magento_MultipleWishlist')->willReturn($extension);
        $factory = $this->createMock(CollectionFactory::class);
        $canLoad = $extension && $nativeMultiple && $loggedIn && $formKey === 'form-key' && $customerWebsite === 2;
        if ($canLoad) {
            $collection = $this->createMock(Collection::class);
            $collection->expects(self::once())->method('filterByCustomerId')->with(5)->willReturnSelf();
            $collection->expects(self::once())->method('setOrder')->with('wishlist_id', 'ASC')->willReturnSelf();
            $collection->method('getIterator')->willReturn(new ArrayIterator(array_map($this->row(...), $rows)));
            $factory->expects(self::once())->method('create')->willReturn($collection);
        } else {
            $factory->expects(self::never())->method('create');
        }

        $result = $this->createMock(Json::class);
        $headers = [];
        $result->expects(self::exactly(2))->method('setHeader')->willReturnCallback(
            static function ($name, $value, $replace) use (&$headers, $result): Json {
                self::assertTrue($replace);
                $headers[$name] = $value;
                return $result;
            }
        );
        $result->expects($status === null ? self::never() : self::once())->method('setHttpResponseCode')
            ->with($status)->willReturnSelf();
        $body = null;
        $result->method('setData')->willReturnCallback(static function ($data) use (&$body, $result): Json {
            $body = $data;
            return $result;
        });
        $json = $this->createStub(JsonFactory::class);
        $json->method('create')->willReturn($result);
        $action = new Lists(
            $request,
            $json,
            $validator,
            $stores,
            $customer,
            $sharing,
            new Config($scope),
            $scope,
            $wishlist,
            $modules,
            $factory,
            new NullLogger()
        );
        self::assertInstanceOf(HttpPostActionInterface::class, $action);
        self::assertSame($result, $action->execute());
        self::assertSame('private, no-store, max-age=0', $headers['Cache-Control']);
        self::assertSame('nosniff', $headers['X-Content-Type-Options']);
        self::assertSame(['lists' => $expected], $body);
    }

    public static function scenarios(): iterable
    {
        yield 'only owned choices' => [
            [[1, 5, 'Birthday'], [2, 9, 'Another account'], [3, 5, 'Café']],
            [['id' => 1, 'name' => 'Birthday'], ['id' => 3, 'name' => 'Café']]
        ];
        yield 'one list uses default' => [[[1, 5, 'Birthday']], []];
        yield 'Open Source uses default' => [[], [], false];
        yield 'native multiple disabled' => [[], [], true, false];
        yield 'anonymous' => [[], [], true, true, false, 'form-key', 2, 401];
        yield 'bad form key' => [[], [], true, true, true, 'bad', 2, 403];
        yield 'malformed form key' => [[], [], true, true, true, ['form-key'], 2, 403];
        yield 'wrong website account' => [[], [], true, true, true, 'form-key', 4, 403];
    }

    private function row(array $values): Wishlist
    {
        [$id, $customerId, $name] = $values;
        $row = $this->createPartialMock(Wishlist::class, ['getId', 'getCustomerId']);
        $row->expects(self::once())->method('getId')->willReturn($id);
        $row->expects(self::once())->method('getCustomerId')->willReturn($customerId);
        $row->setData('name', $name);
        return $row;
    }
}
