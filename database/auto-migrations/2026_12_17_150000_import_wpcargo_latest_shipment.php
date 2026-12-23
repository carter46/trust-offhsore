<?php
/**
 * Import the latest published WPCargo shipment from the old WordPress site dump
 * (database/if0_39634164_wp761.sql → post #4562 WPC009289-CARGO).
 *
 * WP tracking numbers like WPC009289-CARGO are not compatible with this site's
 * digit-only tracking format, so a new 12-digit tracking number is generated.
 * The original WPCargo number is stored in reference_number for traceability.
 *
 * Idempotent: skips if a shipment with reference_number WPC009289-CARGO already exists.
 */

return [
    'id' => '2026_12_17_import_wpcargo_latest_shipment',
    'description' => 'Import latest WPCargo shipment (WPC009289-CARGO) with travel history',
    'up' => function (mysqli $conn) {
        $wpTracking = 'WPC009289-CARGO';

        $check = $conn->prepare('SELECT id FROM shipments WHERE reference_number = ? LIMIT 1');
        if (!$check) {
            throw new Exception('Failed preparing idempotency check: ' . $conn->error);
        }
        $check->bind_param('s', $wpTracking);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();
        if ($existing) {
            return; // already imported
        }

        if (!function_exists('generateTrackingNumber')) {
            throw new Exception('generateTrackingNumber() is not available');
        }

        $trackingNumber = generateTrackingNumber(12);

        // Mapped from WPCargo postmeta for post_id 4562 (published 2026-11-20).
        $senderName = 'Jason JI Han Kawasaki';
        $senderAddress = '410 Baker Street';
        $senderCity = 'Ottawa';
        $senderState = 'Ontario';
        $senderZip = '';
        $senderCountry = 'Greece';
        $senderEmail = 'jason.j.kawasaki@gmail.com';
        $senderPhone = '+1301335152';

        $recipientName = 'Nuryani';
        $recipientAddress = 'No. 11 atas, Jalan kampung jambu 2, kampung jambu Taiping Malaysia 34000';
        $recipientCity = 'Taiping';
        $recipientState = '';
        $recipientZip = '34000';
        $recipientCountry = 'Malaysia';
        $recipientEmail = 'daron2503@gmail.com';
        $recipientPhone = '+601131391277';

        $pickupLocation = 'Greece';
        $dropoffLocation = 'Malaysia';
        $weight = 5.5;
        $dimensions = null;
        $serviceType = 'International Shipping';
        $status = 'On Hold';
        $estimatedDelivery = '2026-11-24 10:00:00';
        $shipmentCreatedAt = '2026-11-20 06:06:21';
        $referenceNumber = $wpTracking;

        $nullFloat = null;
        $nullStr = null;
        $shipmentWorth = null;
        $baseCost = null;
        $clearanceCost = null;
        $totalCost = null;
        $itemImage = null;

        $stmt = $conn->prepare(
            'INSERT INTO shipments (
                tracking_number, sender_name, sender_address, sender_city, sender_state, sender_zip, sender_country,
                sender_email, sender_phone, sender_latitude, sender_longitude,
                recipient_name, recipient_address, recipient_city, recipient_state, recipient_zip, recipient_country,
                recipient_email, recipient_phone, recipient_latitude, recipient_longitude,
                pickup_location, pickup_latitude, pickup_longitude,
                dropoff_location, dropoff_latitude, dropoff_longitude,
                weight, dimensions, service_type, status, estimated_delivery, shipment_created_at,
                reference_number, item_image, shipment_worth, base_cost, clearance_cost, total_cost
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        if (!$stmt) {
            throw new Exception('Failed preparing shipment insert: ' . $conn->error);
        }

        $bindString = 'sssssssssddssssssssddsddsdddsssssssdddd';
        $stmt->bind_param(
            $bindString,
            $trackingNumber,
            $senderName,
            $senderAddress,
            $senderCity,
            $senderState,
            $senderZip,
            $senderCountry,
            $senderEmail,
            $senderPhone,
            $nullFloat,
            $nullFloat,
            $recipientName,
            $recipientAddress,
            $recipientCity,
            $recipientState,
            $recipientZip,
            $recipientCountry,
            $recipientEmail,
            $recipientPhone,
            $nullFloat,
            $nullFloat,
            $pickupLocation,
            $nullFloat,
            $nullFloat,
            $dropoffLocation,
            $nullFloat,
            $nullFloat,
            $weight,
            $dimensions,
            $serviceType,
            $status,
            $estimatedDelivery,
            $shipmentCreatedAt,
            $referenceNumber,
            $itemImage,
            $shipmentWorth,
            $baseCost,
            $clearanceCost,
            $totalCost
        );

        if (!$stmt->execute()) {
            $err = $stmt->error;
            $stmt->close();
            throw new Exception('Failed inserting migrated shipment: ' . $err);
        }
        $shipmentId = (int) $stmt->insert_id;
        $stmt->close();

        $mapStatus = static function ($wpStatus) {
            $s = trim((string) $wpStatus);
            $map = [
                'Pending' => 'Pending',
                'Picked up' => 'Picked Up',
                'Picked Up' => 'Picked Up',
                'On Hold' => 'On Hold',
                'Out for delivery' => 'Out for Delivery',
                'Out for Delivery' => 'Out for Delivery',
                'In Transit' => 'In Transit',
                'Enroute' => 'In Transit',
                'Cancelled' => 'Cancelled',
                'Delivered' => 'Delivered',
            ];
            return $map[$s] ?? $s;
        };

        $parseEventDate = static function ($date, $time) {
            $date = trim((string) $date);
            $time = strtolower(trim((string) $time));
            if ($date === '') {
                return date('Y-m-d H:i:s');
            }
            if (!preg_match('/^(\d{1,2}):(\d{1,2})/', $time, $m)) {
                return $date . ' 00:00:00';
            }
            $hour = (int) $m[1];
            $minute = (int) $m[2];
            $hasAm = strpos($time, 'am') !== false;
            $hasPm = strpos($time, 'pm') !== false;
            if ($hasPm && $hour > 0 && $hour < 12) {
                $hour += 12;
            }
            if ($hasAm && $hour === 12) {
                $hour = 0;
            }
            return sprintf('%s %02d:%02d:00', $date, $hour, $minute);
        };

        // Travel history from wpcargo_shipments_update (sorted oldest → newest).
        $history = [
            [
                'date' => '2026-11-19',
                'time' => '21:42 pm',
                'location' => 'Greece',
                'status' => 'Out for delivery',
                'remarks' => 'Packgage enroute to designated destination.',
            ],
            [
                'date' => '2026-11-20',
                'time' => '06:06 am',
                'location' => 'India',
                'status' => 'In Transit',
                'remarks' => 'Package in transition to designated destination.',
            ],
            [
                'date' => '2026-11-21',
                'time' => '18:05 pm',
                'location' => 'Thailand',
                'status' => 'In Transit',
                'remarks' => 'Package in transition to designated destination.',
            ],
            [
                'date' => '2026-11-22',
                'time' => '10:08 am',
                'location' => 'Indonesia',
                'status' => 'On Hold',
                'remarks' => "Package on hold for custom's inspection, contact courier agent for more information.",
            ],
        ];

        usort($history, static function ($a, $b) use ($parseEventDate) {
            return strcmp(
                $parseEventDate($a['date'], $a['time']),
                $parseEventDate($b['date'], $b['time'])
            );
        });

        $eventStmt = $conn->prepare(
            'INSERT INTO tracking_events (shipment_id, event_type, description, location, event_date) VALUES (?, ?, ?, ?, ?)'
        );
        if (!$eventStmt) {
            throw new Exception('Failed preparing tracking event insert: ' . $conn->error);
        }

        // Initial label event at shipment creation time.
        $labelType = 'Label Created';
        $labelDesc = 'Shipment migrated from WordPress WPCargo (' . $wpTracking . ')';
        $labelLoc = $pickupLocation;
        $eventStmt->bind_param('issss', $shipmentId, $labelType, $labelDesc, $labelLoc, $shipmentCreatedAt);
        if (!$eventStmt->execute()) {
            $err = $eventStmt->error;
            $eventStmt->close();
            throw new Exception('Failed inserting label event: ' . $err);
        }

        foreach ($history as $row) {
            $eventType = $mapStatus($row['status']);
            $description = trim((string) ($row['remarks'] ?? ''));
            if ($description === '') {
                $description = $eventType;
            }
            $location = trim((string) ($row['location'] ?? ''));
            $eventDate = $parseEventDate($row['date'] ?? '', $row['time'] ?? '');
            $eventStmt->bind_param('issss', $shipmentId, $eventType, $description, $location, $eventDate);
            if (!$eventStmt->execute()) {
                $err = $eventStmt->error;
                $eventStmt->close();
                throw new Exception('Failed inserting history event: ' . $err);
            }
        }

        // Extra shipment notes that have no dedicated columns on this platform.
        $adminNote = "Migrated from WPCargo {$wpTracking}. "
            . 'Mode: Air Freight. '
            . 'Courier: White express courier specialist. '
            . 'Carrier ref: BRM1010J. '
            . 'Package: A secured box of gemstones and diamonds. '
            . 'Qty: 1. Weight note: 5.5KG. Freight: 30 CBM.';
        $adminType = 'Admin Note';
        $adminLoc = 'Indonesia';
        $adminDate = '2026-11-22 10:08:00';
        $eventStmt->bind_param('issss', $shipmentId, $adminType, $adminNote, $adminLoc, $adminDate);
        if (!$eventStmt->execute()) {
            $err = $eventStmt->error;
            $eventStmt->close();
            throw new Exception('Failed inserting admin note: ' . $err);
        }
        $eventStmt->close();
    },
];
