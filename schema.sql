-- Verdant — Botanical Atelier PostgreSQL Schema & Seed Data
-- Run with: psql -U postgres -d verdant_atelier -f backend/schema.sql

CREATE TABLE IF NOT EXISTS plants (
    id SERIAL PRIMARY KEY,
    slug VARCHAR(120) NOT NULL UNIQUE,
    name VARCHAR(160) NOT NULL,
    latin VARCHAR(160) NOT NULL,
    image VARCHAR(255) NOT NULL,
    alt TEXT NOT NULL,
    blurb TEXT NOT NULL,
    description TEXT NOT NULL,
    long_description JSONB NOT NULL DEFAULT '[]'::jsonb,
    difficulty VARCHAR(80) NOT NULL,
    light VARCHAR(100) NOT NULL,
    water VARCHAR(100) NOT NULL,
    humidity VARCHAR(100) NOT NULL,
    temperature VARCHAR(60) NOT NULL,
    category VARCHAR(60) NOT NULL,
    category_label VARCHAR(80) NOT NULL,
    tags JSONB NOT NULL DEFAULT '[]'::jsonb,
    featured BOOLEAN NOT NULL DEFAULT FALSE,
    beginner_friendly BOOLEAN NOT NULL DEFAULT FALSE,
    low_light BOOLEAN NOT NULL DEFAULT FALSE,
    size VARCHAR(80) NOT NULL,
    care_note TEXT NOT NULL,
    credit VARCHAR(160) NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_plants_category ON plants (category);
CREATE INDEX IF NOT EXISTS idx_plants_featured ON plants (featured);
CREATE INDEX IF NOT EXISTS idx_plants_sort_order ON plants (sort_order);

CREATE TABLE IF NOT EXISTS gallery_photos (
    id SERIAL PRIMARY KEY,
    src VARCHAR(255) NOT NULL,
    alt TEXT NOT NULL,
    caption VARCHAR(180) NOT NULL,
    location VARCHAR(180) NOT NULL,
    credit VARCHAR(160) NOT NULL,
    ratio VARCHAR(20) NOT NULL CHECK (ratio IN ('landscape', 'portrait', 'square')),
    category VARCHAR(60) NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    UNIQUE (src, caption)
);

CREATE INDEX IF NOT EXISTS idx_gallery_category ON gallery_photos (category);
CREATE INDEX IF NOT EXISTS idx_gallery_sort_order ON gallery_photos (sort_order);

CREATE TABLE IF NOT EXISTS contact_inquiries (
    id SERIAL PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    email VARCHAR(255) NOT NULL,
    phone VARCHAR(30) NULL,
    subject VARCHAR(255) NOT NULL,
    message TEXT NOT NULL,
    plant_slug VARCHAR(120) NULL REFERENCES plants (slug) ON DELETE SET NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'new',
    admin_notes TEXT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS phone VARCHAR(30) NULL;
ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS status VARCHAR(30) NOT NULL DEFAULT 'new';
ALTER TABLE contact_inquiries ADD COLUMN IF NOT EXISTS admin_notes TEXT NULL;

ALTER TABLE plants ADD COLUMN IF NOT EXISTS visible BOOLEAN NOT NULL DEFAULT TRUE;
ALTER TABLE plants ADD COLUMN IF NOT EXISTS meta_title VARCHAR(180) NULL;
ALTER TABLE plants ADD COLUMN IF NOT EXISTS meta_description TEXT NULL;

ALTER TABLE gallery_photos ADD COLUMN IF NOT EXISTS visible BOOLEAN NOT NULL DEFAULT TRUE;

ALTER TABLE services ADD COLUMN IF NOT EXISTS visible BOOLEAN NOT NULL DEFAULT TRUE;
ALTER TABLE services ADD COLUMN IF NOT EXISTS meta_title VARCHAR(180) NULL;
ALTER TABLE services ADD COLUMN IF NOT EXISTS meta_description TEXT NULL;

CREATE TABLE IF NOT EXISTS plant_categories (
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
);

CREATE TABLE IF NOT EXISTS faqs (
    id SERIAL PRIMARY KEY,
    question VARCHAR(255) NOT NULL UNIQUE,
    answer TEXT NOT NULL,
    category VARCHAR(60) NOT NULL DEFAULT 'care',
    visible BOOLEAN NOT NULL DEFAULT TRUE,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS blog_posts (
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
);

CREATE TABLE IF NOT EXISTS testimonials (
    id SERIAL PRIMARY KEY,
    author_name VARCHAR(120) NOT NULL,
    role_or_context VARCHAR(160) NOT NULL DEFAULT 'Studio Visitor',
    quote TEXT NOT NULL,
    plant_name VARCHAR(120) NULL,
    approved BOOLEAN NOT NULL DEFAULT FALSE,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS newsletter_subscribers (
    id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    name VARCHAR(120) NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'active',
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS site_settings (
    setting_key VARCHAR(100) PRIMARY KEY,
    setting_value TEXT NOT NULL DEFAULT '',
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE TABLE IF NOT EXISTS admin_users (
    id SERIAL PRIMARY KEY,
    email VARCHAR(255) NOT NULL UNIQUE,
    full_name VARCHAR(120) NOT NULL DEFAULT 'Studio Director',
    role VARCHAR(60) NOT NULL DEFAULT 'Studio Director',
    password_hash VARCHAR(255) NOT NULL,
    active BOOLEAN NOT NULL DEFAULT TRUE,
    last_login_at TIMESTAMPTZ NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_contact_created_at ON contact_inquiries (created_at DESC);

CREATE TABLE IF NOT EXISTS admin_logs (
    id SERIAL PRIMARY KEY,
    admin_email VARCHAR(255) NOT NULL,
    action VARCHAR(80) NOT NULL,
    entity_type VARCHAR(60) NULL,
    entity_id VARCHAR(120) NULL,
    details TEXT NULL,
    ip_address VARCHAR(45) NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_admin_logs_created_at ON admin_logs (created_at DESC);

CREATE TABLE IF NOT EXISTS services (
    id SERIAL PRIMARY KEY,
    number VARCHAR(10) NOT NULL UNIQUE,
    title VARCHAR(180) NOT NULL,
    strapline VARCHAR(220) NOT NULL,
    description TEXT NOT NULL,
    image VARCHAR(255) NOT NULL,
    alt TEXT NOT NULL,
    points JSONB NOT NULL DEFAULT '[]'::jsonb,
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_services_sort_order ON services (sort_order);

-- Seed Services (5 curated atelier services)
INSERT INTO services (number, title, strapline, description, image, alt, points, sort_order)
VALUES
(
    '01',
    'Indoor plant consultation',
    'The right plant, in the right place',
    'We read the light, the scale and the rhythm of your space, then suggest plants that will genuinely thrive there. A calm, practical starting point — whether it is one considered corner or a whole home.',
    '/images/service-consult.webp',
    'A bright modern room layered with large monstera and philodendron plants',
    '["Light and aspect assessment", "Plant selection and placement", "A considered materials palette"]'::jsonb,
    1
),
(
    '02',
    'Plant care guidance',
    'Confidence, one watering at a time',
    'Clear, honest guidance for the plants you already have. We translate care labels into a simple routine, troubleshoot unhappy leaves, and help you understand what your plant is telling you.',
    '/images/service-care.webp',
    'Hands repotting a healthy houseplant on a work table',
    '["Watering and feeding rhythms", "Repotting and soil guidance", "Troubleshooting plant health"]'::jsonb,
    2
),
(
    '03',
    'Home & office greenery',
    'Living texture for working spaces',
    'Layered greenery for homes, studios and shared workplaces. We plan for light, maintenance and the way people actually move through a space, so the planting feels inevitable rather than added on.',
    '/images/service-office.webp',
    'Modern living room with collected potted plants and natural furniture',
    '["Space-by-space planting plans", "Low-maintenance arrangements", "Care routines for teams"]'::jsonb,
    3
),
(
    '04',
    'Plant styling & arrangement',
    'Composition, not decoration',
    'An editorial eye on pots, levels and foliage. We bring together form, texture and scale to create a considered arrangement — the kind that looks slowly collected over time.',
    '/images/service-arrange.webp',
    'Indoor plants arranged with character along a warmly lit shelf',
    '["Pot and planter direction", "Grouping and composition", "Styling for shelves and corners"]'::jsonb,
    4
),
(
    '05',
    'Gardening support',
    'A little guidance, close to home',
    'Seasonal support for balconies, terraces and the garden beyond the window. Thoughtful practical help for soil, pruning and the small habits that keep a garden growing well.',
    '/images/service-garden.webp',
    'A gardener carefully transplanting a green plant into a new pot',
    '["Seasonal care conversations", "Pruning and soil guidance", "Balcony and terrace planting"]'::jsonb,
    5
)
ON CONFLICT (number) DO NOTHING;

-- Seed Plants (11 curated atelier plants)
INSERT INTO plants (
    slug, name, latin, image, alt, blurb, description, long_description,
    difficulty, light, water, humidity, temperature, category, category_label,
    tags, featured, beginner_friendly, low_light, size, care_note, credit, sort_order
) VALUES
(
    'monstera-deliciosa',
    'Monstera Deliciosa',
    'Monstera deliciosa',
    '/images/monstera.webp',
    'Sculptural monstera houseplant with split leaves in a calm interior',
    'A living sculpture with generous, split leaves and an easygoing nature.',
    'The Monstera is the quiet centrepiece of a room — broad, fenestrated leaves that catch the light and grow with real character. Given a bright corner and a little patience, it rewards you with a new leaf every few weeks.',
    '["The Monstera is the quiet centrepiece of a room. Its broad, fenestrated leaves are designed by nature to let light pass through, creating dappled shadows that move across a wall as the day turns.","Given a bright corner and a little patience, it grows with real character. You can expect a new leaf every few weeks in the warmer months, each one arriving tightly furled before slowly opening to reveal its splits and perforations.","Placement matters. Give it room to lean and climb, and treat a moss pole or a quiet corner as an invitation rather than a constraint. This is a plant that will mark time with you."]'::jsonb,
    'Easygoing',
    'Bright, indirect',
    'Weekly',
    'Moderate to high',
    '18–28°C',
    'tropical',
    'Tropical',
    '["Statement", "Easy care", "Pet-caution"]'::jsonb,
    TRUE,
    TRUE,
    FALSE,
    'Medium–large',
    'Let the top two inches of soil dry between waterings, and wipe leaves to keep them breathing.',
    'Photo: Feyza Yıldırım / Pexels',
    1
),
(
    'snake-plant',
    'Snake Plant',
    'Dracaena trifasciata',
    '/images/snake-plant.webp',
    'Upright green and yellow banded snake plant leaves',
    'Architectural, forgiving and remarkably content in low light.',
    'Few plants are as calm and capable as the Snake Plant. Its upright, banded leaves bring a graphic quality to difficult corners, and it asks very little in return. An honest plant for real life.',
    '["Few plants are as calm and capable as the Snake Plant. Upright, banded leaves create a graphic silhouette that reads as sculpture from across a room, even in a corner that catches little daylight.","It is one of the most forgiving houseplants to grow — ideal for a first plant, for a busy week, or for a room whose light you have not quite worked out yet. It will not make a scene if you forget it.","Keep it dry more than you keep it wet. That single idea will carry you through most of the year."]'::jsonb,
    'Nearly unkillable',
    'Low to bright',
    'Every 2–3 weeks',
    'Low',
    '15–30°C',
    'foliage',
    'Foliage',
    '["Low light", "Beginner", "Architectural"]'::jsonb,
    TRUE,
    TRUE,
    TRUE,
    'Small–medium',
    'Err on the side of less water. It stores moisture in its leaves and dislikes sitting wet.',
    'Photo: cottonbro studio / Pexels',
    2
),
(
    'peace-lily',
    'Peace Lily',
    'Spathiphyllum wallisii',
    '/images/peace-lily.webp',
    'Peace lily with deep green leaves in a warm clay pot',
    'Soft green leaves and quiet white blooms for filtered light.',
    'The Peace Lily has a gentle, almost architectural grace. Glossy leaves rise from the pot while white spathes appear through the warmer months. It is expressive enough to notice when it needs a drink.',
    '["The Peace Lily has a gentle, almost architectural grace. Deep, glossy leaves rise from the pot in a soft fan, and through the warmer months a white spathe will unfold above them like a small, quiet flag.","It thrives in filtered light and the humidity of a lived-in room. It is also communicative: a plant that has gone a little too long without water will let its leaves lower in a way that is easy to read and quick to remedy.","An elegant choice for a bedroom, a shaded corner, or a desk where you would like something living to keep you company."]'::jsonb,
    'Considered',
    'Medium, indirect',
    'Weekly',
    'Moderate to high',
    '18–27°C',
    'flowering',
    'Flowering',
    '["Flowering", "Indirect light", "Statement"]'::jsonb,
    TRUE,
    TRUE,
    FALSE,
    'Small–medium',
    'Keep soil evenly moist but never waterlogged. Drooping leaves are usually a request for water.',
    'Photo: Sami Abdullah / Pexels',
    3
),
(
    'fiddle-leaf-fig',
    'Fiddle Leaf Fig',
    'Ficus lyrata',
    '/images/fiddle-leaf.webp',
    'Fiddle leaf fig tree with broad violin-shaped leaves in a bright room',
    'Sculptural height and broad leaves for the light-filled corner.',
    'A Fiddle Leaf Fig is a commitment in the best sense. Its broad, violin-shaped leaves create height and softness in a room. It prefers a settled spot with bright, filtered light and a steady watering rhythm.',
    '["A Fiddle Leaf Fig is a commitment in the best sense. Its broad, violin-shaped leaves create height and softness, and one good specimen can do the work of a piece of furniture in a room.","It prefers a settled spot: bright, filtered light; a steady watering rhythm; and, most importantly, to be left in peace once it has adjusted. Moving it about is the quickest way to make it uneasy.","In return you get presence — a plant that becomes part of the architecture of a home."]'::jsonb,
    'Considered',
    'Bright, indirect',
    'Weekly',
    'Moderate',
    '18–27°C',
    'tropical',
    'Tropical',
    '["Statement", "Indirect light", "Tall"]'::jsonb,
    TRUE,
    FALSE,
    FALSE,
    'Tall',
    'Choose its spot and leave it be. Rotating slowly helps balanced growth; draughts do not.',
    'Photo: Lachlan Ross / Pexels',
    4
),
(
    'aloe-vera',
    'Aloe Vera',
    'Aloe barbadensis miller',
    '/images/aloe-vera.webp',
    'Aloe vera plant in a natural basket beside a bright window',
    'A sun-loving succulent with sculptural, practical leaves.',
    'Aloe Vera is a sun-loving plant with a sculptural rosette and a long history of practical use. It belongs on a bright windowsill, where its fleshy leaves can drink deep light and dry out fully between drinks.',
    '["Aloe Vera is a sun-loving plant with a sculptural rosette and a long history of practical use. Its fleshy leaves hold water, which means it is far more likely to forgive a missed watering than a generous one.","It belongs on a bright windowsill. Give it direct light and a freely draining cactus mix, and it will stay compact, upright and quietly handsome.","A good plant for a kitchen sill, a studio desk, or anyone who wants something sculptural that asks for very little."]'::jsonb,
    'Easygoing',
    'Bright, direct',
    'Every 3 weeks',
    'Low',
    '15–30°C',
    'succulent',
    'Succulent',
    '["Easy care", "Sun-loving", "Beginner"]'::jsonb,
    TRUE,
    TRUE,
    FALSE,
    'Small',
    'Use a free-draining cactus mix and never let water collect in the pot''s saucer.',
    'Photo: Lidia Bekenova / Pexels',
    5
),
(
    'jade-plant',
    'Jade Plant',
    'Crassula ovata',
    '/images/jade-plant.webp',
    'Glossy jade plant in a terracotta pot on a wooden table',
    'Glossy leaves and a generous nature, grown for years not weeks.',
    'A Jade Plant grows slowly, patiently into a small tree of glossy, fleshy leaves. It is a generous thing to keep — a plant that becomes part of the furniture, quietly marking the years with you.',
    '["A Jade Plant grows slowly and patiently into a small tree of glossy, fleshy leaves. It is a generous thing to keep, and one of the few houseplants that improves with age in quite such a furniture-like way.","It wants bright light and a proper dry spell between waterings. In the cooler months it needs even less. A terracotta pot and a freely draining mix will do most of the work for you.","This is a plant to grow for years, not weeks — an easy companion that quietly marks the passing of time."]'::jsonb,
    'Easygoing',
    'Bright light',
    'Every 2–3 weeks',
    'Low',
    '15–27°C',
    'succulent',
    'Succulent',
    '["Easy care", "Beginner", "Long-lived"]'::jsonb,
    FALSE,
    TRUE,
    TRUE,
    'Small',
    'Give it a sunny spot and a dry spell between waterings. Cooler winter weeks need even less.',
    'Photo: Raymond Petrik / Pexels',
    6
),
(
    'bird-of-paradise',
    'Bird of Paradise',
    'Strelitzia nicolai',
    '/images/about-palm.webp',
    'Sunlit palm-like leaves of a bird of paradise plant reaching upward',
    'Tropical height and paddle leaves for a generous, light-filled room.',
    'Broad paddle leaves on tall stems bring a true sense of the tropics indoors. A slow, stately grower that gives a room real height and movement.',
    '["The Bird of Paradise brings tropical scale into a room — broad, paddle-shaped leaves on tall stems that move gently and cast generous shadows.","It wants as much light as you can give it, and a little patience. Growth is slow but stately, and an established plant has a presence that is hard to imitate with anything else.","A considered choice for a bright studio, a double-height hallway or a south-facing corner."]'::jsonb,
    'Easygoing',
    'Bright, direct',
    'Weekly',
    'Moderate to high',
    '18–30°C',
    'tropical',
    'Tropical',
    '["Statement", "Tall", "Tropical"]'::jsonb,
    TRUE,
    FALSE,
    FALSE,
    'Tall',
    'Water deeply, then let the top layer dry. It prefers a large pot it will not outgrow in a season.',
    'Photo: Yuri Elizegi / Pexels',
    7
),
(
    'pothos',
    'Golden Pothos',
    'Epipremnum aureum',
    '/images/gallery-vines.webp',
    'Lush trailing pothos vines in terracotta pots resting on rustic wooden shelves',
    'Generous trailing vines that root easily and forgive almost anything.',
    'A quiet, trailing plant with heart-shaped leaves that will happily spill from a shelf. One of the easiest and most satisfying plants for a first home.',
    '["The Golden Pothos is generous by nature. Heart-shaped leaves trail from a shelf or climb a support, growing quickly enough to notice and forgiving enough to survive a new routine.","It tolerates lower light than most, though it is happiest in bright, filtered rooms. A weekly check of the soil is all the rhythm it really needs.","It also offers a quiet pleasure: a cutting in water will root within weeks, giving you another plant to share."]'::jsonb,
    'Nearly unkillable',
    'Low to bright',
    'Weekly',
    'Low to moderate',
    '16–28°C',
    'foliage',
    'Foliage',
    '["Low light", "Beginner", "Trailing"]'::jsonb,
    FALSE,
    TRUE,
    TRUE,
    'Small–trailing',
    'Trim leggy vines to encourage fullness; cuttings root readily in a glass of water.',
    'Photo: Jaime Joel Vargas Huacre / Pexels',
    8
),
(
    'fern',
    'Button Fern',
    'Phlebodium aureum',
    '/images/gallery-fern.webp',
    'Delicate fern fronds casting soft shadows in a sunlit glasshouse',
    'Soft, feathery fronds for a shady, humid corner.',
    'Feathery fronds unfurl slowly in the softer light of a bathroom corner. A deeply textured plant that needs dampness and a little quiet.',
    '["Ferns bring a different kind of green — softer, older, and closer to the forest floor. Their fronds unfurl tightly before opening into fine, feathered textures.","The Button Fern wants humidity and soft light. A bathroom window, or a spot near the kitchen where the kettle lives, often suits it better than the brightest room in the house.","Not the most forgiving plant in the collection, but among the most rewarding when you find the right corner."]'::jsonb,
    'Considered',
    'Soft, indirect',
    'Twice weekly',
    'High',
    '16–24°C',
    'foliage',
    'Foliage',
    '["Low light", "Humidity-loving", "Textural"]'::jsonb,
    FALSE,
    FALSE,
    TRUE,
    'Small',
    'Never let it dry out completely. Mist occasionally and keep it away from direct sun and warm radiators.',
    'Photo: Tim Mossholder / Pexels',
    9
),
(
    'zz-plant',
    'ZZ Plant',
    'Zamioculcas zamiifolia',
    '/images/zz-plant.webp',
    'Glossy ZZ plant with upright waxy green fronds in a textured ceramic pot',
    'Polished, architectural fronds that tolerate low light and missed weeks.',
    'The ZZ Plant is almost suspiciously easy. Waxy, upright fronds give it a sculpture-like presence, while its underground rhizomes store enough water to forgive an inconsistent routine.',
    '["The ZZ Plant carries itself like a piece of sculpture: upright, glossy fronds that look almost lacquered, arranged with a natural symmetry that needs no styling.","It is one of the most forgiving plants in the collection. Its rhizomes store water underground, so it tolerates dry spells, lower light and the weeks when life gets busy.","Give it filtered light and a pot that drains freely, and it will remain handsome for years with very little asked of you."]'::jsonb,
    'Nearly unkillable',
    'Low to medium',
    'Every 3–4 weeks',
    'Low',
    '16–26°C',
    'foliage',
    'Foliage',
    '["Low light", "Beginner", "Architectural"]'::jsonb,
    TRUE,
    TRUE,
    TRUE,
    'Small–medium',
    'Let the soil dry completely before watering again. Yellow leaves usually mean too much, not too little.',
    'Photo: Thành Đỗ / Pexels',
    10
),
(
    'rubber-plant',
    'Rubber Plant',
    'Ficus elastica',
    '/images/rubber-plant.webp',
    'Rubber plant with broad glossy leaves in a terracotta pot under soft indoor light',
    'Broad, lacquered leaves with an unmistakable sense of presence.',
    'A confident, upright plant with broad, polished leaves. The Rubber Plant brings scale and a quiet sculptural quality to a bright room, and grows into a genuine statement over time.',
    '["The Rubber Plant brings scale without fuss. Broad, lacquered leaves emerge in a deep bronze before settling into a rich, glossy green, giving it a material quality that reads almost like leather.","It prefers a bright spot with soft, filtered light and a steady watering rhythm. Wipe the leaves now and then; their polish is part of the plant''s character.","With patience it becomes tall and architectural — a living piece of furniture for a bright corner."]'::jsonb,
    'Easygoing',
    'Bright, indirect',
    'Weekly',
    'Moderate',
    '18–27°C',
    'foliage',
    'Foliage',
    '["Statement", "Indirect light", "Tall"]'::jsonb,
    FALSE,
    TRUE,
    FALSE,
    'Medium–tall',
    'Let the top few centimetres dry out between waterings and avoid cold draughts near a bright window.',
    'Photo: cnrdmroglu / Pexels',
    11
)
ON CONFLICT (slug) DO NOTHING;

-- Seed Gallery Photographs (12 curated frames)
INSERT INTO gallery_photos (src, alt, caption, location, credit, ratio, category, sort_order)
VALUES
(
    '/images/gallery-greenhouse.webp',
    'Tropical plants inside a sunlit botanical glasshouse',
    'Under the glass roof',
    'The glasshouse',
    'Mikkel Kvist / Pexels',
    'landscape',
    'glasshouse',
    1
),
(
    '/images/gallery-fern.webp',
    'Fern leaf shadows falling across a glasshouse interior',
    'Fern light',
    'Afternoon, somewhere green',
    'Tim Mossholder / Pexels',
    'portrait',
    'details',
    2
),
(
    '/images/gallery-interior.webp',
    'Large monstera plants in a vintage interior with a wooden door',
    'Living architecture',
    'A room with a view',
    'Gül Işık / Pexels',
    'landscape',
    'interiors',
    3
),
(
    '/images/hero-monstera.webp',
    'A monstera houseplant on a wooden stool in a quiet, pale interior',
    'A quiet corner',
    'At home, with monstera',
    'kaboompics / Pexels',
    'portrait',
    'interiors',
    4
),
(
    '/images/leaf-shadow.webp',
    'Soft silhouettes of monstera leaves cast across a pale wall in afternoon light',
    'Leaf, shadow, wall',
    'A study in light',
    'kaboompics / Pexels',
    'landscape',
    'details',
    5
),
(
    '/images/gallery-lily.webp',
    'A white peace lily flower nestled among deep green leaves',
    'A quiet bloom',
    'Peace lily, in flower',
    'Carolin Wenske / Pexels',
    'landscape',
    'details',
    6
),
(
    '/images/gallery-gardener.webp',
    'A gardener tending a potted shrub on a sunlit glasshouse bench',
    'The daily tending',
    'In the working glasshouse',
    'Anna Shvets / Pexels',
    'landscape',
    'nursery',
    7
),
(
    '/images/gallery-vines.webp',
    'Lush trailing vines in terracotta pots resting on rustic wooden shelves',
    'Potted, patiently',
    'The nursery shelf',
    'Jaime Joel Vargas Huacre / Pexels',
    'portrait',
    'nursery',
    8
),
(
    '/images/about-nursery.webp',
    'A visitor pausing among rows of potted plants in a quiet plant nursery',
    'Choosing slowly',
    'In the nursery',
    'Sasha Kim / Pexels',
    'portrait',
    'nursery',
    9
),
(
    '/images/about-palm.webp',
    'Sunlit palm fronds reaching up inside an indoor botanical greenhouse',
    'Sun through the palms',
    'The palm house',
    'Yuri Elizegi / Pexels',
    'portrait',
    'glasshouse',
    10
),
(
    '/images/service-arrange.webp',
    'Indoor plants arranged with character along a warmly lit shelf',
    'A collected shelf',
    'Living interiors',
    'syd.trgt / Pexels',
    'landscape',
    'interiors',
    11
),
(
    '/images/service-consult.webp',
    'A bright modern room layered with large monstera and philodendron plants',
    'Green architecture',
    'A considered room',
    'Andrea Davis / Pexels',
    'landscape',
    'interiors',
    12
)
ON CONFLICT (src, caption) DO NOTHING;
