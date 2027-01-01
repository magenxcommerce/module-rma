<?php
/**
 * Copyright © MagenX. All rights reserved.
 * SPDX-License-Identifier: MIT
 */
declare(strict_types=1);

namespace Magenx\Rma\Observer;

use Magenx\Rma\Api\Data\CommentInterface;
use Magenx\Rma\Service\AttachmentService;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;

/**
 * magenx_gdpr_customer_anonymize_after: removes who the customer's returns are
 * from, what was written in them and the photos they sent. The returns stay with
 * their order, items, reason, status and dates.
 *
 * The text of staff comments goes too: they greet the customer by name.
 */
class AnonymizeCustomerReturns implements ObserverInterface
{
    private const LABEL = 'Anonymized';

    public function __construct(
        private readonly AttachmentService $attachmentService,
        private readonly ResourceConnection $resource
    ) {
    }

    public function execute(Observer $observer): void
    {
        $customerId = (int)$observer->getEvent()->getData('customer_id');
        $email = (string)$observer->getEvent()->getData('anonymized_email');
        if ($customerId <= 0 || $email === '') {
            return;
        }

        $connection = $this->resource->getConnection();
        $returns = $this->resource->getTableName('rma_entity');
        $rmaIds = array_map('intval', $connection->fetchCol(
            $connection->select()->from($returns, ['entity_id'])->where('customer_id = ?', $customerId)
        ));
        if ($rmaIds === []) {
            return;
        }

        $comments = $this->resource->getTableName('rma_comment');
        $connection->update($comments, ['comment' => self::LABEL], ['rma_id IN (?)' => $rmaIds]);
        $connection->update($comments, ['author_name' => self::LABEL], [
            'rma_id IN (?)' => $rmaIds,
            'author_type = ?' => CommentInterface::AUTHOR_TYPE_CUSTOMER,
        ]);
        $connection->update(
            $returns,
            ['customer_name' => self::LABEL, 'customer_email' => $email],
            ['entity_id IN (?)' => $rmaIds]
        );

        // Last, because a file does not come back when the transaction does.
        foreach ($rmaIds as $rmaId) {
            foreach ($this->attachmentService->getByRmaId($rmaId) as $attachment) {
                $this->attachmentService->deleteAttachment($attachment);
            }
        }
    }
}
