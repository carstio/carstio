<?php

declare(strict_types=1);

namespace App\Service\Export;

use App\Entity\Car\Car;
use App\Entity\Client\Client;
use App\Entity\Client\Company;
use App\Entity\Part\Part;
use App\Entity\Sales\Offer;
use App\Entity\Sales\OfferItem;
use App\Entity\User;
use App\Entity\Workshop\Payment;
use App\Entity\Workshop\WorkOrder;
use App\Entity\Workshop\WorkOrderItem;
use App\Service\Export\ExportColumnType as Type;

/**
 * What a data export contains, file by file.
 *
 * This is the workshop's own work: its clients, their companies and cars,
 * parts, offers, work orders with their lines and payments, and the people
 * who did the work. Settings are left out (they describe this software,
 * not the workshop's work) and so are passwords.
 *
 * Every file has the record's own "id" first and refers to other files by
 * "<file>_id", with the most telling field of that record next to it
 * (client_name, work_order_number, ...), so one file is readable without
 * the others. Uploaded files are listed separately, by
 * {@see AttachmentExporter}.
 *
 * When an entity gains a field that belongs to the workshop's work, add it
 * here: a test fails for a mapped field that is neither exported nor
 * listed as deliberately left out.
 */
final class ExportTables
{
    /**
     * @return list<ExportTable>
     */
    public function all(): array
    {
        $car = [
            'car_id' => ['car.id', Type::Integer],
            'car_license_plate' => ['car.licensePlate', Type::Text],
            'car_vin' => ['car.vin', Type::Text],
            'car_brand' => ['brand.name', Type::Text],
            'car_model' => ['model.name', Type::Text],
        ];
        $carJoins = 'LEFT JOIN car.model model LEFT JOIN model.brand brand';

        return [
            new ExportTable('clients', Client::class, 'client', '', 'client.id', [
                'id' => ['client.id', Type::Integer],
                'name' => ['client.name', Type::Text],
                'first_name' => ['client.firstName', Type::Text],
                'last_name' => ['client.lastName', Type::Text],
                'phone' => ['client.phone', Type::Text],
                'email' => ['client.email', Type::Text],
                'notes' => ['client.notes', Type::Text],
            ]),

            new ExportTable('companies', Company::class, 'company', 'LEFT JOIN company.client client', 'company.id', [
                'id' => ['company.id', Type::Integer],
                'client_id' => ['client.id', Type::Integer],
                'client_name' => ['client.name', Type::Text],
                'name' => ['company.name', Type::Text],
                'city' => ['company.city', Type::Text],
                'address' => ['company.address', Type::Text],
                'identifier' => ['company.identifier', Type::Text],
                'vat_identifier' => ['company.vatIdentifier', Type::Text],
                'vat_registered' => ['company.vat', Type::Boolean],
            ]),

            new ExportTable('cars', Car::class, 'car', 'LEFT JOIN car.client client ' . $carJoins, 'car.id', [
                'id' => ['car.id', Type::Integer],
                'client_id' => ['client.id', Type::Integer],
                'client_name' => ['client.name', Type::Text],
                'brand' => ['brand.name', Type::Text],
                'model' => ['model.name', Type::Text],
                'license_plate' => ['car.licensePlate', Type::Text],
                'vin' => ['car.vin', Type::Text],
            ]),

            new ExportTable('parts', Part::class, 'part', '', 'part.id', [
                'id' => ['part.id', Type::Integer],
                'name' => ['part.name', Type::Text],
                'sku' => ['part.sku', Type::Text],
                'part_number' => ['part.partNumber', Type::Text],
                'brand' => ['part.brand', Type::Text],
                'cost_price' => ['part.costPrice', Type::Decimal],
                'sell_price' => ['part.sellPrice', Type::Decimal],
                'notes' => ['part.notes', Type::Text],
                'active' => ['part.isActive', Type::Boolean],
                'created_at' => ['part.createdAt', Type::DateTime],
                'updated_at' => ['part.updatedAt', Type::DateTime],
            ]),

            new ExportTable(
                'offers',
                Offer::class,
                'offer',
                'LEFT JOIN offer.client client LEFT JOIN offer.car car ' . $carJoins
                    . ' LEFT JOIN offer.workOrder workOrder LEFT JOIN offer.createdBy creator',
                'offer.id',
                [
                    'id' => ['offer.id', Type::Integer],
                    'number' => ['offer.number', Type::Text],
                    'status' => ['offer.status', Type::Text],
                    'title' => ['offer.title', Type::Text],
                    'client_id' => ['client.id', Type::Integer],
                    'client_name' => ['client.name', Type::Text],
                ] + $car + [
                    'valid_until' => ['offer.validUntil', Type::Date],
                    'subtotal_labor' => ['offer.subtotalLabor', Type::Decimal],
                    'subtotal_parts' => ['offer.subtotalParts', Type::Decimal],
                    'discount_amount' => ['offer.discountAmount', Type::Decimal],
                    'tax_amount' => ['offer.taxAmount', Type::Decimal],
                    'total_amount' => ['offer.totalAmount', Type::Decimal],
                    'currency' => ['offer.currencyCode', Type::Text],
                    'notes' => ['offer.notes', Type::Text],
                    'converted_at' => ['offer.convertedAt', Type::DateTime],
                    'work_order_id' => ['workOrder.id', Type::Integer],
                    'work_order_number' => ['workOrder.number', Type::Text],
                    'created_by' => ['creator.fullName', Type::Text],
                    'created_at' => ['offer.createdAt', Type::DateTime],
                    'updated_at' => ['offer.updatedAt', Type::DateTime],
                ],
            ),

            new ExportTable(
                'offer_items',
                OfferItem::class,
                'item',
                'LEFT JOIN item.offer offer LEFT JOIN item.part part',
                'offer.id, item.sortOrder, item.id',
                [
                    'id' => ['item.id', Type::Integer],
                    'offer_id' => ['offer.id', Type::Integer],
                    'offer_number' => ['offer.number', Type::Text],
                    'position' => ['item.sortOrder', Type::Integer],
                    'type' => ['item.type', Type::Text],
                    'name' => ['item.name', Type::Text],
                    'description' => ['item.description', Type::Text],
                    'quantity' => ['item.quantity', Type::Decimal],
                    'unit_price' => ['item.unitPrice', Type::Decimal],
                    'cost_price' => ['item.costPrice', Type::Decimal],
                    'discount_amount' => ['item.discountAmount', Type::Decimal],
                    'tax_rate' => ['item.taxRate', Type::Decimal],
                    'line_total' => ['item.lineTotal', Type::Decimal],
                    'currency' => ['offer.currencyCode', Type::Text],
                    'part_id' => ['part.id', Type::Integer],
                    'created_at' => ['item.createdAt', Type::DateTime],
                ],
            ),

            new ExportTable(
                'work_orders',
                WorkOrder::class,
                'workOrder',
                'LEFT JOIN workOrder.client client LEFT JOIN workOrder.car car ' . $carJoins
                    . ' LEFT JOIN workOrder.createdBy creator',
                'workOrder.id',
                [
                    'id' => ['workOrder.id', Type::Integer],
                    'number' => ['workOrder.number', Type::Text],
                    'status' => ['workOrder.status', Type::Text],
                    'client_id' => ['client.id', Type::Integer],
                    'client_name' => ['client.name', Type::Text],
                ] + $car + [
                    'odometer_reading' => ['workOrder.odometerReading', Type::Integer],
                    'odometer_unit' => ['workOrder.odometerUnit', Type::Text],
                    'source' => ['workOrder.source', Type::Text],
                    'complaint' => ['workOrder.complaint', Type::Text],
                    'diagnosis' => ['workOrder.diagnosis', Type::Text],
                    'notes' => ['workOrder.notes', Type::Text],
                    'subtotal_labor' => ['workOrder.subtotalLabor', Type::Decimal],
                    'subtotal_parts' => ['workOrder.subtotalParts', Type::Decimal],
                    'discount_amount' => ['workOrder.discountAmount', Type::Decimal],
                    'tax_amount' => ['workOrder.taxAmount', Type::Decimal],
                    'total_amount' => ['workOrder.totalAmount', Type::Decimal],
                    'paid_amount' => ['workOrder.paidAmount', Type::Decimal],
                    'currency' => ['workOrder.currencyCode', Type::Text],
                    'payment_status' => ['workOrder.paymentStatus', Type::Text],
                    'opened_at' => ['workOrder.openedAt', Type::DateTime],
                    'scheduled_at' => ['workOrder.scheduledAt', Type::DateTime],
                    'started_at' => ['workOrder.startedAt', Type::DateTime],
                    'completed_at' => ['workOrder.completedAt', Type::DateTime],
                    'closed_at' => ['workOrder.closedAt', Type::DateTime],
                    'created_by' => ['creator.fullName', Type::Text],
                    'created_at' => ['workOrder.createdAt', Type::DateTime],
                    'updated_at' => ['workOrder.updatedAt', Type::DateTime],
                ],
            ),

            new ExportTable(
                'work_order_items',
                WorkOrderItem::class,
                'item',
                'LEFT JOIN item.workOrder workOrder LEFT JOIN item.part part',
                'workOrder.id, item.sortOrder, item.id',
                [
                    'id' => ['item.id', Type::Integer],
                    'work_order_id' => ['workOrder.id', Type::Integer],
                    'work_order_number' => ['workOrder.number', Type::Text],
                    'position' => ['item.sortOrder', Type::Integer],
                    'type' => ['item.type', Type::Text],
                    'name' => ['item.name', Type::Text],
                    'description' => ['item.description', Type::Text],
                    'quantity' => ['item.quantity', Type::Decimal],
                    'unit_price' => ['item.unitPrice', Type::Decimal],
                    'cost_price' => ['item.costPrice', Type::Decimal],
                    'discount_amount' => ['item.discountAmount', Type::Decimal],
                    'tax_rate' => ['item.taxRate', Type::Decimal],
                    'line_total' => ['item.lineTotal', Type::Decimal],
                    'currency' => ['workOrder.currencyCode', Type::Text],
                    'part_id' => ['part.id', Type::Integer],
                    'created_at' => ['item.createdAt', Type::DateTime],
                ],
            ),

            new ExportTable(
                'payments',
                Payment::class,
                'payment',
                'LEFT JOIN payment.workOrder workOrder LEFT JOIN workOrder.client client',
                'payment.id',
                [
                    'id' => ['payment.id', Type::Integer],
                    'work_order_id' => ['workOrder.id', Type::Integer],
                    'work_order_number' => ['workOrder.number', Type::Text],
                    'client_id' => ['client.id', Type::Integer],
                    'client_name' => ['client.name', Type::Text],
                    'amount' => ['payment.amount', Type::Decimal],
                    'currency' => ['workOrder.currencyCode', Type::Text],
                    'method' => ['payment.method', Type::Text],
                    'status' => ['payment.status', Type::Text],
                    'paid_at' => ['payment.paidAt', Type::DateTime],
                    'reference' => ['payment.reference', Type::Text],
                    'note' => ['payment.note', Type::Text],
                    'created_at' => ['payment.createdAt', Type::DateTime],
                ],
            ),

            new ExportTable('users', User::class, 'user', '', 'user.id', [
                'id' => ['user.id', Type::Integer],
                'full_name' => ['user.fullName', Type::Text],
                'email' => ['user.email', Type::Text],
                'roles' => ['user.roles', Type::Text],
                'active' => ['user.isActive', Type::Boolean],
                'language' => ['user.preferredLocale', Type::Text],
                'created_at' => ['user.createdAt', Type::DateTime],
            ]),
        ];
    }
}
