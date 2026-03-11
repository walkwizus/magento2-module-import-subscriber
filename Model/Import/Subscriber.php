<?php

declare(strict_types=1);

namespace Walkwizus\ImportSubscriber\Model\Import;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Json\Helper\Data as JsonHelper;
use Magento\ImportExport\Helper\Data as ImportHelper;
use Magento\ImportExport\Model\Import;
use Magento\ImportExport\Model\Import\Entity\AbstractEntity;
use Magento\ImportExport\Model\Import\ErrorProcessing\ProcessingErrorAggregatorInterface;
use Magento\ImportExport\Model\ResourceModel\Helper;
use Magento\ImportExport\Model\ResourceModel\Import\Data;
use Magento\Newsletter\Model\Subscriber as SubscriberModel;
use Magento\Store\Model\StoreManagerInterface;

class Subscriber extends AbstractEntity
{
    const ENTITY_CODE = 'newsletter_subscriber';
    const TABLE = 'newsletter_subscriber';

    /**
     * @var bool
     */
    protected $needColumnCheck = true;

    /**
     * @var bool
     */
    protected $logInHistory = true;

    /**
     * @var string[]
     */
    protected $_permanentAttributes = ['Email'];

    /**
     * @var string[]
     */
    protected $validColumnNames = [
        'ID',
        'Email',
        'Type',
        'Customer First Name',
        'Customer Last Name',
        'Status',
        'Web Site',
        'Store',
        'Store View'
    ];

    /**
     * @var string[]
     */
    protected $_specialAttributes = [
        'ID',
        'Email',
        'Type',
        'Customer First Name',
        'Customer Last Name',
        'Status',
        'Web Site',
        'Store',
        'Store View'
    ];

    /**
     * @var AdapterInterface
     */
    protected AdapterInterface $connection;

    /**
     * @var ResourceConnection
     */
    private $resource;

    /**
     * @var array
     */
    private array $statusMapping = [
        'Subscribed' => SubscriberModel::STATUS_SUBSCRIBED,
        'Not Active' => SubscriberModel::STATUS_NOT_ACTIVE,
        'Unsubscribed' => SubscriberModel::STATUS_UNSUBSCRIBED,
        'Unconfirmed' => SubscriberModel::STATUS_UNCONFIRMED,
    ];

    /**
     * @param JsonHelper $jsonHelper
     * @param ImportHelper $importExportData
     * @param Data $importData
     * @param ResourceConnection $resource
     * @param Helper $resourceHelper
     * @param ProcessingErrorAggregatorInterface $errorAggregator
     * @param StoreManagerInterface $storeManager
     */
    public function __construct(
        JsonHelper $jsonHelper,
        ImportHelper $importExportData,
        Data $importData,
        ResourceConnection $resource,
        Helper $resourceHelper,
        ProcessingErrorAggregatorInterface $errorAggregator,
        private readonly StoreManagerInterface $storeManager
    ) {
        $this->jsonHelper = $jsonHelper;
        $this->_importExportData = $importExportData;
        $this->_resourceHelper = $resourceHelper;
        $this->_dataSourceModel = $importData;
        $this->resource = $resource;
        $this->connection = $resource->getConnection();
        $this->errorAggregator = $errorAggregator;

        $this->initMessageTemplates();
    }

    /**
     * @return void
     */
    private function initMessageTemplates()
    {
        $this->addMessageTemplate('EmailIsRequired', __('The Email column is required.'));
        $this->addMessageTemplate('InvalidEmail', __('The email format is invalid.'));
    }

    /**
     * @return string
     */
    public function getEntityTypeCode()
    {
        return self::ENTITY_CODE;
    }

    /**
     * @return string[]
     */
    public function getValidColumnNames(): array
    {
        return $this->validColumnNames;
    }

    /**
     * @param array $rowData
     * @param $rowNum
     * @return bool
     */
    public function validateRow(array $rowData, $rowNum): bool
    {
        if (isset($this->_validatedRows[$rowNum])) {
            return !$this->getErrorAggregator()->isRowInvalid($rowNum);
        }

        $email = $rowData['Email'] ?? '';
        if (!$email) {
            $this->addRowError('EmailIsRequired', $rowNum);
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->addRowError('InvalidEmail', $rowNum);
        }

        $this->_validatedRows[$rowNum] = true;
        return !$this->getErrorAggregator()->isRowInvalid($rowNum);
    }

    /**
     * @return bool
     */
    protected function _importData(): bool
    {
        switch ($this->getBehavior()) {
            case Import::BEHAVIOR_DELETE:
                $this->deleteEntity();
                break;
            case Import::BEHAVIOR_REPLACE:
            case Import::BEHAVIOR_APPEND:
            case Import::BEHAVIOR_ADD_UPDATE:
                $this->saveAndReplaceEntity();
                break;
        }
        return true;
    }

    /**
     * @return void
     */
    private function saveAndReplaceEntity()
    {
        while ($bunch = $this->_dataSourceModel->getNextBunch()) {
            $entityList = [];
            foreach ($bunch as $rowNum => $row) {
                if (!$this->validateRow($row, $rowNum)) {
                    continue;
                }
                if ($this->getErrorAggregator()->hasToBeTerminated()) {
                    break;
                }

                $entityList[] = $this->prepareSubscriberData($row);
            }

            if ($entityList) {
                $tableName = $this->connection->getTableName(self::TABLE);
                $this->connection->insertOnDuplicate(
                    $tableName,
                    $entityList,
                    ['subscriber_status', 'store_id']
                );
                $this->countItemsCreated += count($entityList);
            }
        }
    }

    /**
     * @param array $rowData
     * @return array
     */
    private function prepareSubscriberData(array $rowData): array
    {
        $storeCode = $rowData['Store View'] ?? 'default';
        $statusLabel = $rowData['Status'] ?? 'Subscribed';

        try {
            $storeId = (int)$this->storeManager->getStore($storeCode)->getId();
        } catch (\Exception $e) {
            $storeId = (int)$this->storeManager->getDefaultStoreView()->getId();
        }

        return [
            'subscriber_email' => $rowData['Email'],
            'subscriber_status' => $this->statusMapping[$statusLabel] ?? SubscriberModel::STATUS_SUBSCRIBED,
            'store_id' => $storeId,
            'change_status_at' => date('Y-m-d H:i:s')
        ];
    }

    /**
     * @return bool
     */
    private function deleteEntity(): bool
    {
        $emails = [];
        while ($bunch = $this->_dataSourceModel->getNextBunch()) {
            foreach ($bunch as $rowNum => $rowData) {
                if (!$this->validateRow($rowData, $rowNum)) continue;
                $emails[] = $rowData['Email'];
            }
        }
        if ($emails) {
            $this->countItemsDeleted += $this->connection->delete(
                $this->connection->getTableName(self::TABLE),
                $this->connection->quoteInto('subscriber_email IN (?)', array_unique($emails))
            );
            return true;
        }
        return false;
    }
}
