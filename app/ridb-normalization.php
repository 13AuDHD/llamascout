<?php

declare(strict_types=1);

function llama_ridb_normalization_key(
    string $value
): string {
    $value =
        strtoupper(
            trim($value)
        );

    $value =
        preg_replace(
            '/[^A-Z0-9]+/',
            ' ',
            $value
        )
        ?? $value;

    return
        trim(
            preg_replace(
                '/\s+/',
                ' ',
                $value
            )
            ?? $value
        );
}

function llama_ridb_normalization_definitions(): array
{
    static $definitions = [
        'facility_name' => [
            'label' => 'Facility name',
            'category' => 'Facility identity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityName',
            ],
        ],

        'facility_description' => [
            'label' => 'Facility description',
            'category' => 'Facility identity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityDescription',
            ],
        ],

        'facility_directions' => [
            'label' => 'Directions',
            'category' => 'Access',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityDirections',
            ],
        ],

        'facility_latitude' => [
            'label' => 'Latitude',
            'category' => 'Location',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityLatitude',
            ],
        ],

        'facility_longitude' => [
            'label' => 'Longitude',
            'category' => 'Location',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityLongitude',
            ],
        ],

        'facility_geojson' => [
            'label' => 'GeoJSON',
            'category' => 'Location',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'GEOJSON',
            ],
        ],

        'facility_phone' => [
            'label' => 'Facility phone',
            'category' => 'Contact',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityPhone',
            ],
        ],

        'facility_email' => [
            'label' => 'Facility email',
            'category' => 'Contact',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityEmail',
            ],
        ],

        'facility_reservation_url' => [
            'label' => 'Reservation URL',
            'category' => 'Reservations',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityReservationURL',
            ],
        ],

        'facility_use_fee_description' => [
            'label' => 'Use / fee description',
            'category' => 'Pricing',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'FacilityUseFeeDescription',
            ],
        ],

        'facility_last_updated' => [
            'label' => 'RIDB last updated',
            'category' => 'Source metadata',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB Facility schema',
            'aliases' => [
                'LastUpdatedDate',
            ],
        ],

        'site_access' => [
            'label' => 'Site access',
            'category' => 'Access',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard',
            'aliases' => [
                'Site Access',
            ],
        ],

        'parking_type' => [
            'label' => 'Parking / driveway type',
            'category' => 'Parking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Parking Site Feature',
            'aliases' => [
                'Driveway Entry',
                'Driveway Type',
                'Parking Type',
                'RV Parking',
            ],
        ],

        'parking_surface' => [
            'label' => 'Parking / driveway surface',
            'category' => 'Parking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Parking Site Feature',
            'aliases' => [
                'Driveway Surface',
                'Parking Surface',
            ],
        ],

        'parking_grade' => [
            'label' => 'Parking / driveway grade',
            'category' => 'Parking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Parking Site Feature',
            'aliases' => [
                'Driveway Grade',
            ],
        ],

        'parking_length' => [
            'label' => 'Parking / driveway length',
            'category' => 'Parking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Parking Site Feature',
            'aliases' => [
                'Driveway Length',
                'Parking Length',
            ],
        ],

        'double_driveway' => [
            'label' => 'Double driveway',
            'category' => 'Parking',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB legacy attribute',
            'aliases' => [
                'Double Driveway',
            ],
        ],

        'site_length' => [
            'label' => 'Site length',
            'category' => 'Site dimensions',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard',
            'aliases' => [
                'Site Length',
            ],
        ],

        'site_width' => [
            'label' => 'Site width',
            'category' => 'Site dimensions',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard',
            'aliases' => [
                'Site Width',
            ],
        ],

        'overhead_clearance' => [
            'label' => 'Overhead clearance',
            'category' => 'Vehicle fit',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard accessibility detail',
            'aliases' => [
                'Site Height/Overhead Clearance',
                'Overhead Clearance',
            ],
        ],

        'max_vehicle_length' => [
            'label' => 'Max combined length',
            'category' => 'Vehicle fit',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Max Vehicle Length',
                'Max Combined Length',
                'Maximum Combined Length',
                'Max Combined Vehicle Length',
            ],
        ],

        'max_motorhome_length' => [
            'label' => 'Max motorhome length',
            'category' => 'Vehicle fit',
            'treatment' => 'direct',
            'standard_basis' => 'Explicit motorhome-only limit',
            'aliases' => ['Max Motorhome Length', 'Maximum Motorhome Length', 'Max Motor Home Length', 'Maximum Motor Home Length'],
        ],
        'max_trailer_length' => [
            'label' => 'Max trailer length',
            'category' => 'Vehicle fit',
            'treatment' => 'direct',
            'standard_basis' => 'Explicit trailer-only limit',
            'aliases' => ['Max Trailer Length', 'Maximum Trailer Length', 'Max Travel Trailer Length', 'Maximum Travel Trailer Length'],
        ],

        'max_vehicles' => [
            'label' => 'Maximum vehicles',
            'category' => 'Capacity',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Parking Site Feature',
            'aliases' => [
                'Max Num of Vehicles',
                'Maximum Number of Vehicles',
            ],
        ],

        'min_vehicles' => [
            'label' => 'Minimum vehicles',
            'category' => 'Capacity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Min Num of Vehicles',
            ],
        ],

        'base_vehicles' => [
            'label' => 'Base vehicles included',
            'category' => 'Capacity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Base Number of Vehicles',
            ],
        ],

        'max_people' => [
            'label' => 'Maximum people',
            'category' => 'Capacity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Max Num of People',
                'Maximum Number of People',
            ],
        ],

        'min_people' => [
            'label' => 'Minimum people',
            'category' => 'Capacity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Min Num of People',
            ],
        ],

        'base_people' => [
            'label' => 'Base people included',
            'category' => 'Capacity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Base Number of People',
            ],
        ],

        'tent_pad_present' => [
            'label' => 'Tent pad / platform',
            'category' => 'Tent setup',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Tent Pad / Platform',
            'aliases' => [
                'Tent Pad',
                'Tent Pads',
                'Tent Platform',
                'Tent Platforms',
            ],
        ],

        'tent_pad_length' => [
            'label' => 'Tent pad length',
            'category' => 'Tent setup',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Tent Pad / Platform',
            'aliases' => [
                'Tent Pad Length',
            ],
        ],

        'tent_pad_width' => [
            'label' => 'Tent pad width',
            'category' => 'Tent setup',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: Tent Pad / Platform',
            'aliases' => [
                'Tent Pad Width',
            ],
        ],

        'electric_hookup' => [
            'label' => 'Electric hookup',
            'category' => 'Hookups',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: ELECTRIC',
            'aliases' => [
                'Electricity Hookup',
                'Electric Hookup',
                'Electric Hookups',
                'ELECTRIC HOOKUPS',
                'Electrical Hookup',
                'Electrical Hookups',
                'Electric Service',
                'Electrical Service',
            ],
        ],

        'electric_amperage' => [
            'label'=>'Electrical amperage','category'=>'Hookups','treatment'=>'direct',
            'standard_basis'=>'RIDB campsite attribute',
            'aliases'=>['Amps','Amperage','Electric Amps','Electrical Amps','Electric Amperage','Electrical Amperage','Amp Service'],
        ],
        'hookups_available' => [
            'label'=>'Hookups available','category'=>'Hookups','treatment'=>'direct',
            'standard_basis'=>'RIDB campsite attribute',
            'aliases'=>['Hookups','Hookup','Hookups Available','Utility Hookups'],
        ],

        'water_hookup' => [
            'label' => 'Water hookup',
            'category' => 'Hookups',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: WATER',
            'aliases' => [
                'Water Hookup',
                'Water Hookups',
                'WATER HOOKUPS',
            ],
        ],

        'sewer_hookup' => [
            'label' => 'Sewer hookup',
            'category' => 'Hookups',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: SEWER',
            'aliases' => [
                'Sewer Hookup',
                'Sewer Hookups',
                'SEWER HOOKUPS',
            ],
        ],

        'potable_water' => [
            'label' => 'Water availability',
            'category' => 'Water',
            'treatment' => 'source_attributed',
            'standard_basis' => 'Federal Camping Data Standard: WATER TYPE / LOCATION / ACCESS',
            'aliases' => [
                'Water',
                'Water (Seasonal)',
                'WATER (SEASONAL)',
                'Potable Water',
                'Potable Water (Seasonal)',
            ],
        ],

        'campfire_allowed' => [
            'label' => 'Campfires allowed',
            'category' => 'Fire',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: FIRES',
            'aliases' => [
                'Campfire Allowed',
                'Campfires Allowed',
                'Fires Allowed',
            ],
        ],

        'fire_ring' => [
            'label' => 'Fire ring / fire pit',
            'category' => 'Fire',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: CAMPFIRE TYPE / Fire Ring',
            'aliases' => [
                'Fire Pit',
                'Fire Ring',
                'Fire Rings',
                'Campfire Rings',
                'Campfire Ring',
                'Metal Fire Ring',
                'Metal Fire Rings',
                'Metal Campfire Ring',
                'Metal Campfire Rings',
                'Campfire Pit',
                'Campfire Pits',
                'Fire Pits',
                'CAMPFIRE RINGS',
            ],
        ],

        'grill' => [
            'label' => 'Grill / barbecue',
            'category' => 'Cooking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: GRILL',
            'aliases' => [
                'Grill',
                'Grills',
                'GRILLS',
                'BBQ',
                'Campfire Grills',
                'Campsite Grills',
                'Barbecue',
                'Barbecue Grill',
                'Barbecue Grills',
                'BBQ Grill',
                'BBQ Grills',
                'Charcoal Grill',
                'Charcoal Grills',
            ],
        ],

        'picnic_table' => [
            'label' => 'Picnic table',
            'category' => 'Cooking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: OUTDOOR DINING',
            'aliases' => [
                'Picnic Table',
                'Picnic Tables',
                'PICNIC TABLES',
                'Picnic Table at Site',
                'Site Picnic Table',
                'Picnic Tables at Site',
                'Picnic Table Provided',
            ],
        ],

        'food_storage_required' => [
            'label' => 'Food storage required',
            'category' => 'Rules',
            'treatment' => 'direct',
            'standard_basis' => 'Explicit source rule, not equipment presence',
            'aliases' => ['Food Storage Required','Bear Box Required','Bear Locker Required'],
        ],

        'food_storage' => [
            'label' => 'Animal-proof food storage',
            'category' => 'Cooking',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: ANIMAL-PROOF STORAGE',
            'aliases' => [
                'Food Locker',
                'Food Storage Locker',
                'FOOD STORAGE LOCKER',
                'Bear Box',
                'Bear Boxes',
                'Bear Locker',
                'Bear Lockers',
                'Food Lockers',
                'Food Storage Lockers',
            ],
        ],

        'toilet' => [
            'label' => 'Toilet',
            'category' => 'Sanitation',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: TOILET',
            'aliases' => [
                'Pit Toilets',
                'PIT TOILETS',
                'Accessible Pit Toilets',
                'ACCESSIBLE PIT TOILETS',
                'Vault Toilets',
                'Flush Toilets',
                'Toilets',
                'Restrooms',
                'Portable Toilets',
            ],
        ],

        'trash_collection' => [
            'label' => 'Trash collection',
            'category' => 'Sanitation',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'Trash Collection',
                'TRASH COLLECTION',
            ],
        ],

        'pets_allowed' => [
            'label' => 'Pets allowed',
            'category' => 'Rules',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard: PETS',
            'aliases' => [
                'Pets Allowed',
            ],
        ],

        'checkin_time' => [
            'label' => 'Check-in time',
            'category' => 'Operations',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Checkin Time',
                'Check-in Time',
            ],
        ],

        'checkout_time' => [
            'label' => 'Checkout time',
            'category' => 'Operations',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Checkout Time',
                'Check-out Time',
            ],
        ],

        'equipment_mandatory' => [
            'label' => 'Equipment mandatory',
            'category' => 'Rules',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'IS EQUIPMENT MANDATORY',
                'Is Equipment Mandatory',
            ],
        ],

        'proximity_to_water' => [
            'label' => 'Proximity to water',
            'category' => 'Environment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Proximity to Water',
            ],
        ],

        'shade' => [
            'label' => 'Shade',
            'category' => 'Environment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'Federal Camping Data Standard: Campsite Environment Setting',
            'aliases' => [
                'Shade',
            ],
        ],

        'privacy' => [
            'label' => 'Privacy',
            'category' => 'Environment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Privacy',
            ],
        ],

        'quiet_area' => [
            'label' => 'Quiet area',
            'category' => 'Environment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Quiet Area',
            ],
        ],

        'site_rating' => [
            'label' => 'Site rating',
            'category' => 'Source assessment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Site Rating',
            ],
        ],

        'condition_rating' => [
            'label' => 'Condition rating',
            'category' => 'Source assessment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Condition Rating',
            ],
        ],

        'location_rating' => [
            'label' => 'Location rating',
            'category' => 'Source assessment',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Location Rating',
            ],
        ],

        'capacity_size_rating' => [
            'label' => 'Capacity / size rating',
            'category' => 'Capacity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Capacity/Size Rating',
            ],
        ],

        'hike_in_distance' => [
            'label' => 'Hike-in distance',
            'category' => 'Access',
            'treatment' => 'direct',
            'standard_basis' => 'Federal Camping Data Standard accessibility detail',
            'aliases' => [
                'Hike In Distance to Site',
                'Hike-In Distance',
            ],
        ],

        'lantern_post' => [
            'label' => 'Lantern post / hanging feature',
            'category' => 'Site amenity',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'Lantern Pole',
                'Lantern Post',
                'Lantern Posts',
                'LANTERN POSTS',
                'Hanging Feature',
                'Lantern Poles',
                'Lantern Hanger',
                'Lantern Hangers',
            ],
        ],

        'lake_access' => [
            'label' => 'Lake access',
            'category' => 'Water access',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'Lake Access',
                'LAKE ACCESS',
            ],
        ],

        'trailhead' => [
            'label' => 'Trailhead',
            'category' => 'Access',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'Trailheads',
                'TRAILHEADS',
            ],
        ],

        'trailhead_parking' => [
            'label' => 'Trailhead parking',
            'category' => 'Parking',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'Trailhead Parking',
                'TRAILHEAD PARKING',
            ],
        ],


        'accessibility' => [
            'label' => 'Accessibility',
            'category' => 'Accessibility',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency accessibility attribute',
            'aliases' => [
                'Accessibility',
            ],
        ],

        'accessible_occupant_message' => [
            'label' => 'Accessible occupant message',
            'category' => 'Accessibility',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency accessibility attribute',
            'aliases' => [
                'Accessible Occupant Message',
            ],
        ],

        'accessible_boat_ramp' => [
            'label' => 'Accessible boat ramp',
            'category' => 'Accessibility',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'ACCESSIBLE BOAT RAMP',
            ],
        ],

        'accessible_boat_dock' => [
            'label' => 'Accessible boat dock',
            'category' => 'Accessibility',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'ACCESSIBLE BOCK DOCK',
                'ACCESSIBLE BOAT DOCK',
            ],
        ],

        'accessible_campsites' => [
            'label' => 'Accessible campsites',
            'category' => 'Accessibility',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'ACCESSIBLE CAMPSITES',
            ],
        ],

        'recycling' => [
            'label' => 'Recycling',
            'category' => 'Sanitation',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'RECYCLING',
            ],
        ],

        'amphitheater' => [
            'label' => 'Amphitheater',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'AMPHITHEATER',
            ],
        ],

        'geological_attractions' => [
            'label' => 'Geological attractions',
            'category' => 'Nearby / facility feature',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'GEOLOGICAL ATTRACTIONS',
            ],
        ],

        'river_access' => [
            'label' => 'River access',
            'category' => 'Water access',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'RIVER ACCESS',
            ],
        ],

        'scenic_overlooks' => [
            'label' => 'Scenic overlooks',
            'category' => 'Nearby / facility feature',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'SCENIC OVERLOOKS',
            ],
        ],

        'visitor_center' => [
            'label' => 'Visitor center',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'VISITOR CENTER',
            ],
        ],

        'self_pay_station' => [
            'label' => 'Self-pay station',
            'category' => 'Payments',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'SELF PAY STATION',
            ],
        ],

        'day_use_area' => [
            'label' => 'Day-use area',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'DAY USE AREA',
            ],
        ],

        'fishing_pier' => [
            'label' => 'Fishing pier',
            'category' => 'Water access',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'FISHING PIER',
            ],
        ],

        'picnic_shelter' => [
            'label' => 'Picnic shelter',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'PICNIC SHELTERS',
                'Picnic Shelter',
                'Picnic Pavilion',
                'Picnic Pavilions',
            ],
        ],

        'playground' => [
            'label' => 'Playground',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'PLAYGROUND',
            ],
        ],

        'full_hookup' => [
            'label' => 'Full hookup',
            'category' => 'Hookups',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency campsite attribute',
            'aliases' => [
                'Full Hookup',
                'Full Hookups',
            ],
        ],

        'electricity_available' => [
            'label' => 'Electricity available',
            'category' => 'Hookups',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'ELECTRICITY',
            ],
        ],

        'drinking_water' => [
            'label' => 'Drinking water',
            'category' => 'Water',
            'treatment' => 'source_attributed',
            'standard_basis' => 'Federal Camping Data Standard: WATER TYPE / LOCATION / ACCESS',
            'aliases' => [
                'Drinking Water',
                'Drinking Water (Seasonal)',
                'DRINKING WATER (HAND PUMP)',
                'DRINKING WATER (PEAK SEASON)',
            ],
        ],

        'flush_toilet' => [
            'label' => 'Flush toilet',
            'category' => 'Sanitation',
            'treatment' => 'source_attributed',
            'standard_basis' => 'Federal Camping Data Standard: TOILET',
            'aliases' => [
                'FLUSH TOILETS (SEASONAL)',
            ],
        ],

        'campfire_circle' => [
            'label' => 'Campfire circle',
            'category' => 'Fire',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'CAMPFIRE CIRCLES',
            ],
        ],

        'max_horses' => [
            'label' => 'Maximum horses',
            'category' => 'Equestrian',
            'treatment' => 'direct',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Max Num of Horses',
            ],
        ],

        'paved_parking' => [
            'label' => 'Paved parking',
            'category' => 'Parking',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => [
                'PAVED PARKING',
            ],
        ],

        'platform' => [
            'label' => 'Platform',
            'category' => 'Site amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB campsite attribute',
            'aliases' => [
                'Platform',
            ],
        ],

        'bed_type' => [
            'label' => 'Bed type',
            'category' => 'Lodging',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB lodging campsite attribute',
            'aliases' => [
                'Bed Type',
            ],
        ],

        'bed_count' => [
            'label' => 'Number of beds',
            'category' => 'Lodging',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB lodging campsite attribute',
            'aliases' => [
                'Num of Beds',
            ],
        ],

        'bedroom_count' => [
            'label' => 'Number of bedrooms',
            'category' => 'Lodging',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB lodging campsite attribute',
            'aliases' => [
                'Num of Bedrooms',
            ],
        ],

        'room_count' => [
            'label' => 'Number of rooms',
            'category' => 'Lodging',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB lodging campsite attribute',
            'aliases' => [
                'Num of Rooms',
            ],
        ],

        // Shared campground amenity names (not private lodging attributes).
        'accessible_restrooms' => [
            'label' => 'Accessible restrooms',
            'category' => 'Sanitation',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Accessible Restrooms','Accessible Restroom','Accessible Toilets','Accessible Toilet',
                'Accessible Flush Toilets','ADA Accessible Restrooms'],
        ],
        'shared_showers' => [
            'label' => 'Shared showers',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Showers','Shower','Hot Showers','Shower Facilities'],
        ],
        'shared_dump_station' => [
            'label' => 'Dump station',
            'category' => 'Sanitation',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Dump Station','Dump Stations','RV Dump Station','Sanitary Dump Station','Sewage Dump Station'],
        ],
        'shared_laundry' => [
            'label' => 'Laundry',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Laundry','Laundry Facilities','Laundromat'],
        ],
        'shared_wifi' => [
            'label' => 'WiFi',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['WiFi','Wi-Fi','Free WiFi'],
        ],
        'shared_dishwashing' => [
            'label' => 'Dishwashing station',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Dishwashing Station','Dishwashing Stations','Dishwashing Sink'],
        ],
        'shared_dog_park' => [
            'label' => 'Dog park',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Dog Park','Dog Parks'],
        ],
        'shared_camp_store' => [
            'label' => 'Camp store',
            'category' => 'Facility amenity',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB / agency amenity',
            'aliases' => ['Camp Store','Campground Store'],
        ],

        'shower_bath_type' => [
            'label' => 'Shower / bath type',
            'category' => 'Lodging',
            'treatment' => 'source_attributed',
            'standard_basis' => 'RIDB lodging campsite attribute',
            'aliases' => [
                'Shower/Bath Type',
            ],
        ],

        'internal_map_x' => [
            'label' => 'Internal map X',
            'category' => 'Internal campground map',
            'treatment' => 'layout_only',
            'standard_basis' => 'RIDB campground layout coordinate',
            'aliases' => [
                'Map X Coordinate',
            ],
        ],

        'internal_map_y' => [
            'label' => 'Internal map Y',
            'category' => 'Internal campground map',
            'treatment' => 'layout_only',
            'standard_basis' => 'RIDB campground layout coordinate',
            'aliases' => [
                'Map Y Coordinate',
            ],
        ],

        'placed_on_map' => [
            'label' => 'Placed on internal map',
            'category' => 'Internal campground map',
            'treatment' => 'layout_only',
            'standard_basis' => 'RIDB campground layout coordinate',
            'aliases' => [
                'Placed on Map',
            ],
        ],
    ];
    return $definitions;
}

function llama_ridb_normalization_alias_index(): array
{
    // Immutable catalog: build the index only once per PHP request.
    static $index = null;
    if ($index !== null) return $index;
    $index = [];

    foreach (
        llama_ridb_normalization_definitions()
        as $canonical => $definition
    ) {
        foreach (
            (array) (
                $definition['aliases']
                ?? []
            )
            as $alias
        ) {
            $index[
                llama_ridb_normalization_key(
                    (string) $alias
                )
            ] = $canonical;
        }
    }

    return $index;
}

function llama_ridb_length_feet(mixed $raw): ?float
{
    if (!is_scalar($raw) || is_bool($raw)) return null;
    if (!preg_match('/^(\\d+(?:\\.\\d+)?)\\s*(?:ft\\.?|feet|foot|\\x27)?$/iD',trim((string)$raw),$m)) return null;
    $feet=(float)$m[1];
    return is_finite($feet) && $feet>0 && $feet<=1000 ? $feet : null;
}

/** Refuse conflicting or nonnumeric source measurements. */
function llama_ridb_combined_length(array $rows): ?float
{
    $values=[];
    foreach ($rows as $row) {
        $raw=trim((string)($row['value'] ?? ''));
        if ($raw==='') continue;
        $length=llama_ridb_length_feet($raw);
        if ($length===null) return null;
        $values[]=$length;
    }
    return $values && count(array_unique($values,SORT_REGULAR))===1 ? $values[0] : null;
}

function llama_ridb_normalization_match(
    string $attributeName
): ?array {
    $definitions =
        llama_ridb_normalization_definitions();

    $index =
        llama_ridb_normalization_alias_index();

    $key =
        llama_ridb_normalization_key(
            $attributeName
        );

    $canonical =
        $index[$key]
        ?? null;

    if (
        $canonical === null
        || !isset(
            $definitions[$canonical]
        )
    ) {
        return null;
    }

    return
        array_merge(
            [
                'canonical' =>
                    $canonical,
            ],
            $definitions[$canonical]
        );
}

function llama_ridb_normalization_report(
    PDO $ridbDb
): array {
    if (
        !function_exists(
            'llama_ridb_schema_attribute_catalog'
        )
    ) {
        throw new RuntimeException(
            'RIDB schema helper is required.'
        );
    }

    $catalog =
        llama_ridb_schema_attribute_catalog(
            $ridbDb
        );

    $mapped = [];
    $unmapped = [];
    $mappedSiteOccurrences = 0;
    $unmappedSiteOccurrences = 0;

    foreach (
        (array) (
            $catalog['attributes']
            ?? []
        )
        as $attribute
    ) {
        $name =
            (string) (
                $attribute[
                    'attribute_name'
                ]
                ?? ''
            );

        $match =
            llama_ridb_normalization_match(
                $name
            );

        if ($match === null) {
            $unmapped[] =
                $attribute;

            $unmappedSiteOccurrences +=
                (int) (
                    $attribute[
                        'sites_seen'
                    ]
                    ?? 0
                );

            continue;
        }

        $canonical =
            (string) $match[
                'canonical'
            ];

        if (!isset($mapped[$canonical])) {
            $mapped[$canonical] = [
                'canonical' =>
                    $canonical,

                'label' =>
                    (string) $match[
                        'label'
                    ],

                'category' =>
                    (string) $match[
                        'category'
                    ],

                'treatment' =>
                    (string) $match[
                        'treatment'
                    ],

                'standard_basis' =>
                    (string) $match[
                        'standard_basis'
                    ],

                'aliases_seen' =>
                    [],

                'sites_seen' =>
                    0,

                'sites_nonblank' =>
                    0,

                'examples' =>
                    [],
            ];
        }

        $mapped[$canonical][
            'aliases_seen'
        ][] =
            $name;

        $mapped[$canonical][
            'sites_seen'
        ] +=
            (int) (
                $attribute[
                    'sites_seen'
                ]
                ?? 0
            );

        $mapped[$canonical][
            'sites_nonblank'
        ] +=
            (int) (
                $attribute[
                    'sites_nonblank'
                ]
                ?? 0
            );

        foreach (
            (array) (
                $attribute['examples']
                ?? []
            )
            as $example
        ) {
            if (
                !in_array(
                    $example,
                    $mapped[$canonical][
                        'examples'
                    ],
                    true
                )
                && count(
                    $mapped[$canonical][
                        'examples'
                    ]
                ) < 8
            ) {
                $mapped[$canonical][
                    'examples'
                ][] =
                    $example;
            }
        }

        $mappedSiteOccurrences +=
            (int) (
                $attribute[
                    'sites_seen'
                ]
                ?? 0
            );
    }

    $mapped =
        array_values($mapped);

    usort(
        $mapped,
        static function (
            array $a,
            array $b
        ): int {
            $category =
                strnatcasecmp(
                    (string) $a['category'],
                    (string) $b['category']
                );

            if ($category !== 0) {
                return $category;
            }

            return
                strnatcasecmp(
                    (string) $a['label'],
                    (string) $b['label']
                );
        }
    );

    usort(
        $unmapped,
        static fn (
            array $a,
            array $b
        ): int =>
            (int) (
                $b['sites_seen']
                ?? 0
            )
            <=>
            (int) (
                $a['sites_seen']
                ?? 0
            )
    );

    return [
        'site_count' =>
            (int) (
                $catalog['site_count']
                ?? 0
            ),

        'source_attribute_count' =>
            (int) (
                $catalog[
                    'attribute_count'
                ]
                ?? 0
            ),

        'canonical_count' =>
            count($mapped),

        'mapped_source_attribute_count' =>
            (int) (
                $catalog[
                    'attribute_count'
                ]
                ?? 0
            )
            - count($unmapped),

        'unmapped_source_attribute_count' =>
            count($unmapped),

        'mapped_site_occurrences' =>
            $mappedSiteOccurrences,

        'unmapped_site_occurrences' =>
            $unmappedSiteOccurrences,

        'mapped' =>
            $mapped,

        'unmapped' =>
            $unmapped,
    ];
}

function llama_ridb_normalization_treatment_label(
    string $treatment
): string {
    return match ($treatment) {
        'direct' =>
            'Direct structured import',

        'source_attributed' =>
            'Import with RIDB attribution',

        'layout_only' =>
            'Keep for campground layout',

        default =>
            'Review before import',
    };
}


/** Exact clock times only; reject overflow, ranges, and nonzero seconds. */
function llama_ridb_exact_time(mixed $raw): ?string
{
    if (!is_scalar($raw) || is_bool($raw)) return null;
    $text=strtoupper(trim((string)$raw));
    // RIDB sometimes appends AM to a zero-hour (24-hour) value.
    // The redundant suffix is harmless only when it agrees with the hour.
    if (preg_match('/^(0{1,2})(?::([0-5][0-9]))?(?::00)?\s*AM$/D',$text,$m)) {
        return sprintf('00:%02d',(int)($m[2]??0));
    }
    if (preg_match('/^(1[3-9]|2[0-3]):([0-5][0-9])(?::00)?\s*PM$/D',$text,$m)) {
        return sprintf('%02d:%02d',(int)$m[1],(int)$m[2]);
    }
    if (preg_match('/^(1[0-2]|0?[1-9])(?::([0-5][0-9]))?(?::00)?\s*(AM|PM)$/D',$text,$m)) {
        return sprintf('%02d:%02d', ((int)$m[1]%12)+($m[3]==='PM'?12:0),(int)($m[2]??0));
    }
    if (preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])(?::00)?$/D',$text,$m)) {
        return sprintf('%02d:%02d',(int)$m[1],(int)$m[2]);
    }
    return null;
}

/** Strict shared flags: a nonempty string such as "No" is not truthy evidence. */
function llama_ridb_exact_bool(mixed $raw): ?bool
{
    if (is_bool($raw)) return $raw;
    if (!is_scalar($raw)) return null;
    return match (strtolower(trim((string)$raw))) {
        '1','y','yes','true','present','available','allowed'=>true,
        '0','n','no','false','none','not present','not available','not allowed'=>false,
        default=>null,
    };
}
