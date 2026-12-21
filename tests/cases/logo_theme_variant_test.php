<?php
// Which logos get a second, recoloured version for the other theme.

require_once WALLOS_ROOT . '/includes/logo_theme_variant.php';

// A 100x100 transparent picture with filled boxes: [x, y, width, height, [r, g, b]].
function logo_theme_picture($boxes)
{
    $image = imagecreatetruecolor(100, 100);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    foreach ($boxes as [$x, $y, $width, $height, $rgb]) {
        imagefilledrectangle($image, $x, $y, $x + $width - 1, $y + $height - 1, imagecolorallocate($image, ...$rgb));
    }
    return $image;
}

wallos_test('black lettering beside a coloured mark gets a variant', function () {
    $image = logo_theme_picture([[0, 40, 30, 20, [230, 160, 0]], [40, 40, 60, 5, [0, 0, 0]], [40, 55, 60, 5, [0, 0, 0]]]);

    assert_same('dark', classifyLogoTextColor($image), 'the lettering is what needs recolouring');
});

wallos_test('colour on a dark backing is left alone', function () {
    $image = logo_theme_picture([[5, 5, 90, 90, [40, 40, 42]], [35, 25, 30, 50, [230, 160, 0]]]);

    assert_same(null, classifyLogoTextColor($image), 'inverting the backing would put a light box on the dark theme');
});

wallos_test('a plain black mark still gets a variant', function () {
    $image = logo_theme_picture([[10, 10, 80, 80, [0, 0, 0]]]);

    assert_same('dark', classifyLogoTextColor($image), 'without colour the shape itself is the ink');
});
