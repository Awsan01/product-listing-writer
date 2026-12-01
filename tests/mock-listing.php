<?php
/**
 * Shared by tests/mock-anthropic.php and tests/mock-gemini.php. Returns [$seen, $listings].
 *
 * Canned listing for the perfume in tests/fixtures/blue-spirit.webp, using only what the photo and its labels show.
 * A few values are messy on purpose (spaces, a hashtag without #, a sixth feature, a literal "\n") so the tests
 * can see the server sanitize them.
 */
declare(strict_types=1);

$seen = [
    'ar' => ['product' => 'عطر رجالي Blue Spirit من House of Morais', 'items' => ['زجاجة زرقاء بنقوش بيضاء', 'غطاء شفاف مربع', 'علبة سوداء', 'أو دو بارفان 100 مل', 'بخاخ']],
    'en' => ['product' => 'House of Morais Blue Spirit men’s perfume', 'items' => ['Blue bottle with a white pattern', 'Clear square cap', 'Black box', '100 ml eau de parfum', 'Spray']],
    'tr' => ['product' => 'House of Morais Blue Spirit erkek parfümü', 'items' => ['Beyaz desenli mavi şişe', 'Şeffaf kare kapak', 'Siyah kutu', '100 ml eau de parfum', 'Sprey']],
];
$listings = [
    'ar' => [
        'title' => '  عطر Blue Spirit للرجال من House of Morais – أو دو بارفان 100 مل  ',
        'short' => 'عطر رجالي بتركيز أو دو بارفان في زجاجة زرقاء مزخرفة بغطاء شفاف مربع، داخل علبة سوداء أنيقة.',
        'description' => "عطر Blue Spirit من House of Morais بتركيز أو دو بارفان، مخصص للرجال ويأتي بتصميم عصري أنيق. زجاجته المربعة بلون أزرق تزينها نقوش بيضاء، مع طوق فضي وغطاء شفاف مربع يعكس الضوء.\\n\\nيأتي بحجم 100 مل مع بخاخ، داخل علبة سوداء فاخرة بملصق أبيض، ليكون هدية جاهزة أو إضافة مميزة إلى مجموعتك. خيار واثق للاستخدام اليومي وللسهرات.",
        'features' => ['• أو دو بارفان للرجال', 'الحجم: 100 مل مع بخاخ', 'زجاجة مربعة زرقاء بنقوش بيضاء', 'غطاء شفاف مربع وطوق فضي', 'علبة سوداء بملصق أبيض', 'ميزة سادسة للاختبار'],
        'keywords' => ['عطر رجالي', 'عطر Blue Spirit', 'عطور House of Morais', 'أو دو بارفان رجالي', 'عطر 100 مل', 'عطر هدية للرجال', 'عطور رجالية فاخرة', 'عطر بزجاجة زرقاء', 'عطر رجالي'],
        'meta' => 'عطر Blue Spirit للرجال من House of Morais، أو دو بارفان 100 مل بخاخ في زجاجة زرقاء مزخرفة وعلبة هدايا سوداء.',
        'caption' => "حضور يلفت الأنظار مع Blue Spirit 💙\nعطر رجالي من House of Morais، اطلبه الآن.",
        'hashtags' => ['#عطور_رجالية', 'عطر رجالي', '#بلو_سبيريت', '#هدايا_رجالية', '#عطور'],
    ],
    'en' => [
        'title' => 'House of Morais Blue Spirit Eau de Parfum for Men – 100 ml',
        'short' => '  A men’s eau de parfum in a blue patterned glass bottle with a clear square cap, presented in a black box.',
        'description' => "Blue Spirit by House of Morais is an eau de parfum made for men, with a clean, modern look. The square glass bottle has a blue tint with a white splash pattern, a silver collar and a clear, chunky square cap that catches the light.\n\nIt comes in 100 ml with a natural spray, inside a sleek black box with a white label, ready to give as a gift or to keep on your shelf. A confident choice for every day and for evenings out.",
        'features' => ['Eau de parfum for men', '100 ml (3.4 fl oz) natural spray', 'Square glass bottle with a blue and white pattern', 'Clear square cap and silver collar', 'Black gift box with a white label', 'A sixth feature for testing'],
        'keywords' => ['men’s perfume', 'House of Morais Blue Spirit', 'Blue Spirit perfume', 'eau de parfum for men', '100 ml perfume', 'men’s fragrance gift', 'perfume gift for men', 'blue perfume bottle'],
        'meta' => 'House of Morais Blue Spirit eau de parfum for men, a 100 ml spray in a blue patterned bottle with a black gift box.',
        'caption' => "Blue Spirit, in a bottle made to stand out 💙\nHouse of Morais eau de parfum for men. Order yours today.",
        'hashtags' => ['#mensperfume', 'blue spirit', '#houseofmorais', '#eaudeparfum', '#perfumegift'],
    ],
    'tr' => [
        'title' => 'House of Morais Blue Spirit Erkek Parfümü EDP 100 ml',
        'short' => 'Şeffaf kare kapaklı, mavi desenli cam şişede ve siyah kutusunda sunulan bir erkek eau de parfum.',
        'description' => "House of Morais Blue Spirit, erkekler için hazırlanmış bir eau de parfum. Mavi tonlu kare cam şişesi beyaz desenlerle süslenmiş; gümüş rengi boyun halkası ve ışığı yansıtan şeffaf kare kapağıyla modern ve şık bir görünüm sunuyor.\n\n100 ml doğal sprey olarak, beyaz etiketli siyah bir kutu içinde gelir; hediye etmeye ya da koleksiyonunuza eklemeye hazır. Her gün ve özel akşamlar için kendinden emin bir seçim.",
        'features' => ['Erkekler için eau de parfum', '100 ml (3.4 fl oz) doğal sprey', 'Mavi-beyaz desenli kare cam şişe', 'Şeffaf kare kapak ve gümüş halka', 'Beyaz etiketli siyah hediye kutusu', 'Test için altıncı özellik'],
        'keywords' => ['erkek parfümü', 'House of Morais Blue Spirit', 'Blue Spirit parfüm', 'erkek eau de parfum', '100 ml parfüm', 'erkeğe hediye parfüm', 'lüks erkek parfümü', 'mavi şişe parfüm'],
        'meta' => 'House of Morais Blue Spirit erkek eau de parfum; mavi desenli şişede ve siyah hediye kutusunda 100 ml sprey.',
        'caption' => "Blue Spirit ile fark edilin 💙\nHouse of Morais erkek parfümü, hemen sipariş verin.",
        'hashtags' => ['#erkekparfümü', 'blue spirit', '#houseofmorais', '#parfüm', '#hediye'],
    ],
];

return [$seen, $listings];
