<?php

declare(strict_types=1);

/**
 * Ensures all Verdant 2.0 PostgreSQL tables, columns, and verified seed records exist
 * idempotently without overwriting existing studio edits.
 */
function ensureVerdantSchema(PDO $pdo): void
{
    static $bootstrapped = false;
    if ($bootstrapped) {
        return;
    }

    // Extend existing tables safely
    $pdo->exec('ALTER TABLE plants ADD COLUMN IF NOT EXISTS visible BOOLEAN NOT NULL DEFAULT TRUE');
    $pdo->exec('ALTER TABLE plants ADD COLUMN IF NOT EXISTS meta_title VARCHAR(180) NULL');
    $pdo->exec('ALTER TABLE plants ADD COLUMN IF NOT EXISTS meta_description TEXT NULL');

    $pdo->exec('ALTER TABLE gallery_photos ADD COLUMN IF NOT EXISTS visible BOOLEAN NOT NULL DEFAULT TRUE');

    $pdo->exec('ALTER TABLE services ADD COLUMN IF NOT EXISTS visible BOOLEAN NOT NULL DEFAULT TRUE');
    $pdo->exec('ALTER TABLE services ADD COLUMN IF NOT EXISTS meta_title VARCHAR(180) NULL');
    $pdo->exec('ALTER TABLE services ADD COLUMN IF NOT EXISTS meta_description TEXT NULL');

    $pdo->exec('ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS phone VARCHAR(30) NULL');
    $pdo->exec("ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS status VARCHAR(30) NOT NULL DEFAULT 'new'");
    $pdo->exec('ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS admin_notes TEXT NULL');

    // Categories
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS plant_categories (
            id SERIAL PRIMARY KEY,
            slug VARCHAR(60) NOT NULL UNIQUE,
            label VARCHAR(80) NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            image VARCHAR(255) NOT NULL DEFAULT '/images/gallery-vines.webp',
            visible BOOLEAN NOT NULL DEFAULT TRUE,
            meta_title VARCHAR(180) NULL,
            meta_description TEXT NULL,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // FAQs
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS faqs (
            id SERIAL PRIMARY KEY,
            question VARCHAR(255) NOT NULL UNIQUE,
            answer TEXT NOT NULL,
            category VARCHAR(60) NOT NULL DEFAULT 'care',
            visible BOOLEAN NOT NULL DEFAULT TRUE,
            sort_order INTEGER NOT NULL DEFAULT 0,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // Botanical Journal / Blog
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS blog_posts (
            id SERIAL PRIMARY KEY,
            slug VARCHAR(140) NOT NULL UNIQUE,
            title VARCHAR(200) NOT NULL,
            author VARCHAR(120) NOT NULL DEFAULT 'Verdant Studio',
            category VARCHAR(80) NOT NULL DEFAULT 'Plant Care',
            excerpt TEXT NOT NULL,
            content JSONB NOT NULL DEFAULT '[]'::jsonb,
            featured_image VARCHAR(255) NOT NULL DEFAULT '/images/gallery-greenhouse.webp',
            alt TEXT NOT NULL DEFAULT '',
            published BOOLEAN NOT NULL DEFAULT TRUE,
            meta_title VARCHAR(180) NULL,
            meta_description TEXT NULL,
            published_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // Testimonials (strictly genuine — no fabricated entries seeded)
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS testimonials (
            id SERIAL PRIMARY KEY,
            author_name VARCHAR(120) NOT NULL,
            role_or_context VARCHAR(160) NOT NULL DEFAULT 'Studio Visitor',
            quote TEXT NOT NULL,
            plant_name VARCHAR(120) NULL,
            approved BOOLEAN NOT NULL DEFAULT FALSE,
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // Newsletter Subscribers
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS newsletter_subscribers (
            id SERIAL PRIMARY KEY,
            email VARCHAR(255) NOT NULL UNIQUE,
            name VARCHAR(120) NULL,
            status VARCHAR(30) NOT NULL DEFAULT 'active',
            ip_address VARCHAR(45) NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // Website & Homepage Settings
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS site_settings (
            setting_key VARCHAR(100) PRIMARY KEY,
            setting_value TEXT NOT NULL DEFAULT '',
            updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // Admin Users
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS admin_users (
            id SERIAL PRIMARY KEY,
            email VARCHAR(255) NOT NULL UNIQUE,
            full_name VARCHAR(120) NOT NULL DEFAULT 'Studio Director',
            role VARCHAR(60) NOT NULL DEFAULT 'Studio Director',
            password_hash VARCHAR(255) NOT NULL,
            active BOOLEAN NOT NULL DEFAULT TRUE,
            last_login_at TIMESTAMPTZ NULL,
            created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
        )"
    );

    // Seed default categories if empty
    $catCount = (int) $pdo->query('SELECT COUNT(*) FROM plant_categories')->fetchColumn();
    if ($catCount === 0) {
        $catStmt = $pdo->prepare(
            'INSERT INTO plant_categories (slug, label, description, image, visible, sort_order)
             VALUES (:slug, :label, :description, :image, TRUE, :sort_order)
             ON CONFLICT (slug) DO NOTHING'
        );
        $defaultCats = [
            ['tropical', 'Tropical', 'Generous leaves for bright, humid spots', '/images/cat-tropical.webp', 1],
            ['foliage', 'Foliage', 'Structure and texture, all year round', '/images/cat-foliage.webp', 2],
            ['flowering', 'Flowering', 'Quiet blooms among deep green', '/images/cat-flowering.webp', 3],
            ['succulent', 'Succulents', 'Sculptural forms for a sunny sill', '/images/cat-succulent.webp', 4],
        ];
        foreach ($defaultCats as [$slug, $label, $desc, $img, $order]) {
            $catStmt->execute([
                ':slug' => $slug,
                ':label' => $label,
                ':description' => $desc,
                ':image' => $img,
                ':sort_order' => $order,
            ]);
        }
    }

    // Seed default FAQs if empty
    $faqCount = (int) $pdo->query('SELECT COUNT(*) FROM faqs')->fetchColumn();
    if ($faqCount === 0) {
        $faqStmt = $pdo->prepare(
            'INSERT INTO faqs (question, answer, category, visible, sort_order)
             VALUES (:question, :answer, :category, TRUE, :sort_order)
             ON CONFLICT (question) DO NOTHING'
        );
        $defaultFaqs = [
            ['Which plants are best for beginners?', 'Snake plants, jade plants, aloe vera and most pothos varieties are wonderfully forgiving. Begin with two or three plants that suit the light you actually have, rather than the light you wish you had. A settled routine matters more than a long list.', 'beginners', 1],
            ['How often should indoor plants be watered?', 'Less often than most people expect. Check the top two to three centimetres of soil with a finger or a wooden stick; water only when that layer feels dry. Most houseplants need considerably less in winter, and a pot with proper drainage is more important than a strict calendar.', 'water-light', 2],
            ['Which plants need indirect sunlight?', 'Monsteras, peace lilies, fiddle leaf figs, ferns and philodendrons all enjoy bright, filtered light — the kind of soft daylight that sits a metre or two back from a sunny window. Avoid harsh afternoon sun directly on their leaves, especially in summer.', 'water-light', 3],
            ['How can I keep my plants healthy?', 'Start with the fundamentals: the right light, a free-draining pot and a watering rhythm that lets roots breathe. Wipe leaves occasionally, rotate the plant toward the light and look under the leaves now and then for pests. Most plant problems begin in the soil, long before they show on a leaf.', 'care', 4],
            ['What are the best indoor plants for small spaces?', 'Snake plants bring height without width. Jade plants stay compact on a sunny sill, aloe vera works beautifully in a bright kitchen, and a peace lily can remain comfortably small in a modest pot. Use vertical ground — a shelf, a ledge, a hanging planter — and let one plant have presence.', 'beginners', 5],
            ['Do you offer plant care after a purchase?', 'Every plant in this collection comes with care guidance, and the studio is always happy to talk through light, watering or a change of season. This website is an introduction; a conversation is where the real care begins.', 'studio', 6],
            ['What does bright, indirect light actually mean?', 'It means plenty of daylight without a direct line of sun landing on the leaves. A metre or two back from a south- or west-facing window, behind a sheer curtain, or in a room that stays bright through the day usually fits the description.', 'water-light', 7],
            ['Should I repot a new plant straight away?', 'Usually not. Give a new plant a few weeks to settle into its new light and rhythm first. Repot only if the roots are visibly circling the pot, water runs straight through, or the mix is holding far too much moisture.', 'care', 8],
            ['How do I know which plant suits my room?', 'Start with the light and the everyday reality: how many hours of daylight reach the spot, how warm the room stays, and how much watering you honestly want to do. Choose a plant whose needs match the room rather than fighting to change the room for the plant.', 'beginners', 9],
            ['Can I visit or speak to someone before choosing?', 'Yes — write to the studio and arrange a conversation. This site is an introduction to the collection, so enquiries about a particular plant, a room or a service are best discussed directly by email.', 'studio', 10],
        ];
        foreach ($defaultFaqs as [$q, $a, $cat, $order]) {
            $faqStmt->execute([
                ':question' => $q,
                ':answer' => $a,
                ':category' => $cat,
                ':sort_order' => $order,
            ]);
        }
    }

    // Seed Botanical Journal articles if empty
    $blogCount = (int) $pdo->query('SELECT COUNT(*) FROM blog_posts')->fetchColumn();
    if ($blogCount === 0) {
        $blogStmt = $pdo->prepare(
            'INSERT INTO blog_posts (slug, title, author, category, excerpt, content, featured_image, alt, published, meta_title, meta_description)
             VALUES (:slug, :title, :author, :category, :excerpt, :content::jsonb, :featured_image, :alt, TRUE, :meta_title, :meta_description)
             ON CONFLICT (slug) DO NOTHING'
        );
        $defaultPosts = [
            [
                'understanding-bright-indirect-light',
                'Understanding Bright, Indirect Light in Real Rooms',
                'Verdant Studio',
                'Light & Placement',
                'A practical way to read the windows in your home before choosing a plant.',
                [
                    'Most care labels ask for bright, indirect light, yet few explain what that looks like in an ordinary apartment. In practice, it means a spot where a plant can see a generous patch of open sky without the sun resting directly on its leaves through midday.',
                    'Stand where you plan to place your pot and look toward the window. If you can comfortably read a book there without switching on a lamp for most of the day, and harsh afternoon beams do not scorch the wall, you have bright indirect light.',
                    'Notice how light shifts across seasons. A south-facing sill in winter can be gentle enough for foliage plants, whereas the same spot in May may call for stepping the pot a metre or two back into the room.',
                ],
                '/images/cat-foliage.webp',
                'Architectural indoor foliage plants bathed in bright indirect window light',
                'Understanding Bright, Indirect Light — Verdant Botanical Journal',
                'How to evaluate window light in your home and place indoor plants where they genuinely thrive.',
            ],
            [
                'best-indoor-plants-for-beginners',
                'Choosing Your First Three Houseplants',
                'Verdant Studio',
                'Beginner Guides',
                'Why starting with three resilient companions beats crowding a windowsill on day one.',
                [
                    'The quiet secret to keeping houseplants well is not owning a shelf of rare varieties — it is learning the rhythm of two or three forgiving plants first.',
                    'A Snake Plant teaches patience with water, thriving in lower light and dry spells. A Golden Pothos shows you when it is thirsty through a subtle softening of its leaves. A ZZ Plant rewards consistency without demanding weekly attention.',
                    'When you live with three dependable plants for a season, you quickly begin to read soil moisture, dry air, and changing daylight instinctively.',
                ],
                '/images/collection-beginner.webp',
                'Three beginner-friendly potted houseplants arranged in terracotta pots',
                'Choosing Your First Three Houseplants — Verdant Botanical Journal',
                'Start your indoor garden with resilient beginner houseplants matched to real light and routines.',
            ],
            [
                'how-to-care-for-monstera-deliciosa',
                'Living With a Monstera Deliciosa',
                'Verdant Studio',
                'Species Focus',
                'Giving broad split leaves the room, light, and support they naturally look for.',
                [
                    'Monstera deliciosa earns its popularity through honesty: when it receives steady, filtered daylight and a well-aerated potting mix, each new leaf unfolds larger and more deeply fenestrated than the last.',
                    'Avoid watering on a fixed calendar. Check the top five centimetres of mix with your fingers and water thoroughly only when that upper layer has dried. Excess water sitting in a saucer is far more harmful than a slightly late watering.',
                    'Every month or two, wipe the broad leaves gently with a damp cloth so dust never blocks the daylight they rely on.',
                ],
                '/images/cat-tropical.webp',
                'Tropical broad-leaved houseplants thriving in warm conservatory daylight',
                'Living With a Monstera Deliciosa — Verdant Botanical Journal',
                'Practical care notes on watering, potting mix, and light for Monstera deliciosa indoors.',
            ],
            [
                'common-watering-mistakes-and-drainage',
                'Why Drainage Matters More Than Your Watering Schedule',
                'Verdant Studio',
                'Water & Soil',
                'Most indoor plant stress begins below the surface when roots run short of air.',
                [
                    'Roots need oxygen just as much as they need moisture. When potting soil stays saturated for days, root hairs struggle to breathe, leading to yellowing lower leaves that often look indistinguishable from thirst.',
                    'Always pair a plant with a pot that has a clear drainage hole and a chunky, breathable mix suited to its species — bark and perlite for tropical aroids, grit and coarse sand for succulents.',
                    'After watering thoroughly, empty the saucer fifteen minutes later. That single habit prevents more houseplant setbacks than any fertilizer.',
                ],
                '/images/about-roots.webp',
                'Healthy white roots and chunky aerated soil beside unglazed terracotta drainage pots',
                'Why Drainage Matters More Than Your Watering Schedule — Verdant Botanical Journal',
                'Learn how soil aeration, drainage holes, and seasonal watering prevent root stress in houseplants.',
            ],
        ];
        foreach ($defaultPosts as [$slug, $title, $author, $cat, $excerpt, $content, $img, $alt, $mt, $md]) {
            $blogStmt->execute([
                ':slug' => $slug,
                ':title' => $title,
                ':author' => $author,
                ':category' => $cat,
                ':excerpt' => $excerpt,
                ':content' => json_encode($content, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':featured_image' => $img,
                ':alt' => $alt,
                ':meta_title' => $mt,
                ':meta_description' => $md,
            ]);
        }
    }

    // Seed default site settings if missing
    $defaultSettings = [
        'hero_headline_line1' => 'Bring Nature',
        'hero_headline_line2' => 'Closer to Home.',
        'hero_subtext' => 'Discover beautiful plants and thoughtfully curated botanical collections that bring freshness, natural elegance, and life into your everyday spaces.',
        'home_video_url' => '',
        'home_video_heading' => 'Slow light. Deep green.',
        'home_video_subheading' => 'A living calm.',
        'about_headline' => 'Rooted in Nature. Designed for Living.',
        'about_story' => 'We see plants as more than decoration. They are living sculpture — quiet presences that soften a room, slow the pace, and remind us to care for something beyond ourselves.',
        'cta_headline' => 'Let Nature Become Part of Your Story.',
        'cta_subtext' => 'Explore our botanical collections and discover the beauty of bringing plants into your spaces.',
        'contact_email' => 'thegreatlordvicky185@gmail.com',
        'contact_phone' => '',
        'instagram_url' => 'https://www.instagram.com/itsvicky.root',
        'pinterest_url' => 'https://www.pinterest.com/',
        'footer_description' => 'A botanical atelier for considered greenery — plants chosen for character, cared for from the root, and placed to belong.',
        'seo_default_title' => 'Verdant — Botanical Nursery & Atelier',
        'seo_default_description' => 'Discover thoughtfully curated houseplants, botanical styling services, and honest plant care guidance from Verdant.',
    ];

    $settingStmt = $pdo->prepare(
        'INSERT INTO site_settings (setting_key, setting_value)
         VALUES (:k, :v)
         ON CONFLICT (setting_key) DO NOTHING'
    );
    foreach ($defaultSettings as $k => $v) {
        $settingStmt->execute([':k' => $k, ':v' => $v]);
    }

    $bootstrapped = true;
}
