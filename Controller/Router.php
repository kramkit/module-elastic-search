<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Content;
use Magento\Framework\App\Action\Forward;
use Magento\Framework\App\ActionFactory;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\App\RouterInterface;

class Router implements RouterInterface
{
    public function __construct(private readonly Config $config, private readonly ActionFactory $actions)
    {
    }

    public function match(RequestInterface $request)
    {
        $route = $this->config->get('content/route');
        if (!$request->isGet() || !$this->config->enabled() || !Content::validRoute($route)) {
            return null;
        }
        $parts = explode('/', trim((string)$request->getPathInfo(), '/'));
        if (count($parts) !== 2 || $parts[0] !== $route) {
            return null;
        }
        $term = rawurldecode($parts[1]);
        if ($term === '' || strpbrk($term, '/\\') !== false || $term === '..' || $term === '.') {
            return null;
        }
        $request->setModuleName('catalogsearch')->setControllerName('result')->setActionName('index');
        $request->setPathInfo('/catalogsearch/result/index')->setParam('q', $term);
        return $this->actions->create(Forward::class);
    }
}
