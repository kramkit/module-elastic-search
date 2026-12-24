<?php
declare(strict_types=1);

namespace KramKit\ElasticSearch\Plugin;

use KramKit\ElasticSearch\Model\Config;
use KramKit\ElasticSearch\Model\Content;
use KramKit\ElasticSearch\Model\RequestPolicy;
use Magento\Cms\Controller\Noroute\Index;
use Magento\Framework\App\Request\Http;
use Magento\Framework\Controller\Result\RedirectFactory;

final class MissingPage
{
    public function __construct(
        private readonly Config $config,
        private readonly Http $request,
        private readonly Content $content,
        private readonly RedirectFactory $redirects
    ) {
    }

    public function aroundExecute(Index $subject, callable $proceed)
    {
        if ($this->request->isGet() && $this->config->enabled() && $this->config->get('content/notfound')) {
            $path = rawurldecode((string)$this->request->getOriginalPathInfo());
            if (preg_match('~(?:^|/)([\p{L}\p{N}][\p{L}\p{N} _-]{2,99})\.html?$~iuD', $path, $match)
                && !preg_match('~/(?:media|static|pub|rest|graphql|checkout|customer|catalogsearch|kksearch)/~i', $path)
                && !preg_match('/\d{7,}/u', $match[1])) {
                $term = trim(str_replace(['-', '_'], ' ', $match[1]));
                if (RequestPolicy::valid($term, $this->config->number('autocomplete/maximum', 10, 128))) {
                    return $this->redirects->create()->setUrl($this->content->resultsUrl($term));
                }
            }
        }
        return $proceed();
    }
}
