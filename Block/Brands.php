<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Block;

use KramKit\ElasticSearch\Model\BrandDirectory;
use Magento\Catalog\Block\Product\AbstractProduct;
use Magento\Catalog\Block\Product\Context;

class Brands extends AbstractProduct
{
    private ?array $brandList = null;

    public function __construct(Context $context, private BrandDirectory $brands, array $data = [])
    {
        parent::__construct($context, $data);
    }

    public function all(): array
    {
        return $this->brandList ??= $this->brands->brands();
    }

    public function featured(): array
    {
        return $this->brands->featured();
    }

    public function current(): ?array
    {
        $value = $this->getRequest()->getParam('id');
        $id = is_scalar($value) ? (int)$value : 0;
        return $this->all()[$id] ?? null;
    }

    public function pageNumber(): int
    {
        $value = $this->getRequest()->getParam('p', 1);
        return is_scalar($value) ? max(1, min(100000, (int)$value)) : 1;
    }

    public function products()
    {
        $brand = $this->current();
        $products = $brand ? $this->brands->products($brand['id'], $this->pageNumber()) : null;
        return $products ? $this->_addProductAttributesAndPrices($products) : null;
    }
}
