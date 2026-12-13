<?php

// Shared, descriptive labels used across folders. Never promote free-form project or client
// names from an individual file into a prompt sent for another file.
$studio = [
    '3d-render'       => '3D render',
    'poster'          => 'Poster',
    'ui'              => 'UI',
    'motion-graphics' => 'Motion graphics',
    'typography'      => 'Typography',
    'mockup'          => 'Mockup',
    'animation'       => 'Animation',
    '3d-animation'    => '3D animation',
    'landscape'       => 'Landscape',
    'collage'         => 'Collage',
    'product'         => 'Product',
    'packaging'       => 'Packaging',
    'architecture'    => 'Architecture',
];

return [
    'studio'   => $studio,
    'synonyms' => [
        '3d-render'       => ['3d render', '3d rendering'],
        '3d-animation'    => ['3d animation'],
        'motion-graphics' => ['motion graphics', 'motion design'],
        'ui'              => ['user interface', 'interface design'],
        'mockup'          => ['mock-up', 'mock up'],
        'photo'           => ['photography'],
        '3d-model'        => ['3d model'],
    ],
    // Keep the keys available for historical decisions and explicit administrator opt-in.
    'inactive' => [
        'poster-flyer', 'classroom-instruction', 'lab-work', 'students-studying', 'graduation',
        'classroom', 'lab-space', 'gym-athletics-facility', 'esports-arena', 'cafeteria-dining',
        'parking-lot', 'nursing-health', 'culinary', 'volleyball', 'soccer', 'baseball-softball', 'esports-match',
    ],
    'terms' => [
        ...$studio,
        'photo'               => 'Photo', 'screenshot' => 'Screenshot', 'illustration' => 'Illustration', 'diagram' => 'Diagram',
        'chart'               => 'Chart', 'document' => 'Document', 'poster-flyer' => 'Poster or flyer', 'logo' => 'Logo',
        'map'                 => 'Map', '3d-model' => '3D model', 'video-footage' => 'Video footage', 'slide-presentation' => 'Slide presentation',
        'portrait'            => 'Portrait', 'group-photo' => 'Group photo', 'classroom-instruction' => 'Classroom instruction',
        'lab-work'            => 'Lab work', 'students-studying' => 'Students studying', 'graduation' => 'Graduation',
        'campus-event'        => 'Campus event', 'performance-stage' => 'Performance or stage',
        'campus-exterior'     => 'Campus exterior', 'building-interior' => 'Building interior', 'library' => 'Library',
        'classroom'           => 'Classroom', 'lab-space' => 'Lab space', 'gym-athletics-facility' => 'Gym or athletics facility',
        'esports-arena'       => 'Esports arena', 'cafeteria-dining' => 'Cafeteria or dining', 'parking-lot' => 'Parking lot',
        'aerial-drone'        => 'Aerial or drone',
        'nursing-health'      => 'Nursing and health', 'engineering-manufacturing' => 'Engineering and manufacturing',
        'culinary'            => 'Culinary', 'art-design' => 'Art and design', 'music' => 'Music', 'science' => 'Science',
        'computer-technology' => 'Computer technology', 'esports-gaming' => 'Esports and gaming', 'automotive' => 'Automotive',
        'business-office'     => 'Business and office',
        'signage'             => 'Signage', 'merchandise' => 'Merchandise',
        'basketball'          => 'Basketball', 'volleyball' => 'Volleyball', 'soccer' => 'Soccer',
        'baseball-softball'   => 'Baseball or softball', 'esports-match' => 'Esports match',
    ],
];
