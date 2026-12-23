<?php
/**
 * Import WPCargo shipment WPC054285-CARGO (Jung Kawasaki → Lisa chandra)
 * from database/if0_39634164_wp761.sql (post #4546).
 *
 * WP tracking is not compatible with this site's digit-only format, so a new
 * 12-digit tracking number is generated. Original WPCargo number is kept in
 * reference_number.
 *
 * Idempotent: skips if reference_number WPC054285-CARGO already exists.
 */

return [
    'id' => '2026_12_17_import_wpcargo_wpc054285',
    'description' => 'Import WPCargo shipment WPC054285-CARGO (Lisa chandra) with full travel history',
    'up' => function (mysqli $conn) {
        $wpTracking = 'WPC054285-CARGO';

        $check = $conn->prepare('SELECT id FROM shipments WHERE reference_number = ? LIMIT 1');
        if (!$check) {
            throw new Exception('Failed preparing idempotency check: ' . $conn->error);
        }
        $check->bind_param('s', $wpTracking);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();
        if ($existing) {
            return;
        }

        if (!function_exists('generateTrackingNumber')) {
            throw new Exception('generateTrackingNumber() is not available');
        }

        $trackingNumber = generateTrackingNumber(12);

        $senderName = 'Jung Kawasaki';
        $senderAddress = '410 Baker Street';
        $senderCity = 'Ottawa';
        $senderState = 'Ontario';
        $senderZip = '';
        $senderCountry = 'Greece';
        $senderEmail = 'jungkawasaki220@gmail.com';
        $senderPhone = '+1 365-400-2063';

        $recipientName = 'Lisa chandra';
        $recipientAddress = '980A Buangkok crescent #05-101';
        $recipientCity = 'Singapore';
        $recipientState = '';
        $recipientZip = '531980';
        $recipientCountry = 'Singapore';
        $recipientEmail = 'chandra_lisa65@yahoo.com';
        $recipientPhone = '+65 97398589';

        $pickupLocation = 'Greece';
        $dropoffLocation = 'Singapore';
        $weight = 5.5;
        $dimensions = null;
        $serviceType = 'International Shipping';
        $status = 'On Hold';
        $estimatedDelivery = '2026-10-08 00:00:00';
        $shipmentCreatedAt = '2026-10-03 14:36:42';
        $referenceNumber = $wpTracking;

        $nullFloat = null;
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

        // Full WPCargo history for post 4546 (sorted oldest → newest below).
        $history = [
            [
                'date' => '2026-10-03',
                'time' => '14:19 pm',
                'location' => 'Greece',
                'status' => 'Out for delivery',
                'remarks' => 'Packgage enroute to designated destination.',
            ],
            [
                'date' => '2026-10-04',
                'time' => '11:05 am',
                'location' => 'India',
                'status' => 'In Transit',
                'remarks' => 'Package in transition to designated destination.',
            ],
            [
                'date' => '2026-10-04',
                'time' => '18:06 pm',
                'location' => 'Thailand',
                'status' => 'In Transit',
                'remarks' => 'Package in transition to designated destination.',
            ],
            [
                'date' => '2026-10-05',
                'time' => '10:44 am',
                'location' => 'Indonesia',
                'status' => 'On Hold',
                'remarks' => "Package on hold for custom's inspection, contact courier agent for more information.",
            ],
            [
                'date' => '2026-10-10',
                'time' => '00:13 am',
                'location' => 'Vietnam',
                'status' => 'Enroute',
                'remarks' => 'Packgage Enroute to designated destination.',
            ],
            [
                'date' => '2026-10-10',
                'time' => '10:15 am',
                'location' => 'Vietnamese custom border.',
                'status' => 'On Hold',
                'remarks' => 'Package on hold for vietnamese customs inspection, as Per due regulations.',
            ],
            [
                'date' => '2026-10-12',
                'time' => '09:39 am',
                'location' => 'Malyasia Borderline',
                'status' => 'In Transit',
                'remarks' => "Package in transit approaching it's destination.",
            ],
            [
                'date' => '2026-10-13',
                'time' => '02:52 am',
                'location' => 'Malaysia',
                'status' => 'On Hold',
                'remarks' => 'Packgage on hold for immigration inspection.',
            ],
            [
                'date' => '2026-10-20',
                'time' => '09:17 am',
                'location' => 'Malaysia(Approaching Singapore borders)',
                'status' => 'In Transit',
                'remarks' => 'Package enroute to designated destination.',
            ],
            [
                'date' => '2026-10-22',
                'time' => '09:36 am',
                'location' => 'Malaysia–Singapore border.',
                'status' => 'On Hold',
                'remarks' => 'Packgage on hold by Malaysian taskforce officials.',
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

        $adminNote = "Migrated from WPCargo {$wpTracking}. "
            . 'Mode: Sea Transport. '
            . 'Courier: White express courier specialist. '
            . 'Carrier ref: XXX1010CHJ. '
            . 'Package: A secured box of gemstones and diamonds. '
            . 'Weight note: 5.5KG.';
        $adminType = 'Admin Note';
        $adminLoc = 'Malaysia–Singapore border.';
        $adminDate = '2026-10-22 09:36:00';
        $eventStmt->bind_param('issss', $shipmentId, $adminType, $adminNote, $adminLoc, $adminDate);
        if (!$eventStmt->execute()) {
            $err = $eventStmt->error;
            $eventStmt->close();
            throw new Exception('Failed inserting admin note: ' . $err);
        }
        $eventStmt->close();
    },
];
