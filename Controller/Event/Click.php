<?php

declare(strict_types=1);

namespace KramKit\ElasticSearch\Controller\Event;

use KramKit\ElasticSearch\Model\Analytics\Recorder;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Data\Form\FormKey\Validator;
use Magento\Store\Model\StoreManagerInterface;

class Click implements HttpPostActionInterface
{
    public function __construct(
        private RequestInterface $request,
        private JsonFactory $json,
        private Validator $validator,
        private StoreManagerInterface $stores,
        private Recorder $recorder
    ) {
    }

    public function execute()
    {
        $token = $this->request->getParam('token');
        $type = $this->request->getParam('type');
        $id = $this->request->getParam('id', 0);
        $formKey = $this->request->getParam('form_key');
        if (is_string($token) && strlen($token) <= 8192 && is_string($type)
            && (is_string($id) || is_int($id)) && is_string($formKey)
            && $this->validator->validate($this->request)
        ) {
            $this->recorder->click($token, $type, (int)$id, (int)$this->stores->getStore()->getId());
        }
        return $this->json->create()->setData(['ok' => true]);
    }
}
