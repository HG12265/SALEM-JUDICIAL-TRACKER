<?php
/**
 * JUDICIAL TRACK — Phase 01 Homepage
 * Salem District Judiciary
 */

declare(strict_types=1);

$pageTitle = 'JUDICIAL TRACK — Salem District Judiciary';
$pageDescription = 'A unified digital platform for secure case bundle tracking, document management, file movement and custody monitoring across Salem District Judiciary.';
$activeNav = 'home';
$basePath = '';

require __DIR__ . '/../includes/header.php';

/**
 * Return inline SVG markup for capability card icons.
 */
function jt_capability_icon(string $iconKey): string
{
    $icons = [
        'bundle' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 6a2 2 0 0 1 2-2h4.5l2 2H18a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6z"/><path d="M8 12h8"/><path d="M8 16h5"/></svg>',
        'qr-doc' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 3h7l5 5v11a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M14 3v5h5"/><rect x="8.5" y="11" width="3" height="3"/><rect x="13" y="11" width="2.5" height="2.5"/><rect x="8.5" y="15.5" width="2.5" height="2.5"/><path d="M13 15.5h2.5v2.5"/></svg>',
        'movement' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h13"/><polyline points="14 5 17 8 14 11"/><path d="M20 16H7"/><polyline points="10 13 7 16 10 19"/></svg>',
        'access' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3l7 3v5c0 4.8-3 8.8-7 10-4-1.2-7-5.2-7-10V6l7-3z"/><path d="M9.5 12l1.8 1.8L15 10"/></svg>',
        'records' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="4" y="4" width="16" height="6" rx="1.5"/><rect x="4" y="14" width="16" height="6" rx="1.5"/><path d="M9 7h6"/><path d="M9 17h6"/></svg>',
        'audit' => '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9 4h6a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H9a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/><path d="M10 4.5h4"/><path d="M10 10h4"/><path d="M10 14h2.5"/><path d="M10 17.5l1.2 1.2L14 16"/></svg>',
    ];

    return $icons[$iconKey] ?? '';
}

$capabilities = [
    [
        'icon' => 'bundle',
        'title' => 'Case Bundle Tracking',
        'description' => 'Identify and monitor physical case bundles throughout their lifecycle.',
    ],
    [
        'icon' => 'qr-doc',
        'title' => 'Document QR Tracking',
        'description' => 'Identify and trace every individual case document using unique QR codes.',
    ],
    [
        'icon' => 'movement',
        'title' => 'File Movement & Custody',
        'description' => 'Maintain accountable dispatch, receipt and return records.',
    ],
    [
        'icon' => 'access',
        'title' => 'Secure Staff Access',
        'description' => 'Provide structured court-wise, section-wise and table-wise access.',
    ],
    [
        'icon' => 'records',
        'title' => 'Record Management',
        'description' => 'Organise and locate physical case bundles and stored records.',
    ],
    [
        'icon' => 'audit',
        'title' => 'Reports & Audit',
        'description' => 'Maintain traceable movement history and administrative activity records.',
    ],
];
?>

        <!-- Section C: Hero Section -->
        <section class="hero-section" id="home" aria-labelledby="hero-heading">
            <div class="container hero-grid">
                <div class="hero-content">
                    <p class="hero-eyebrow">JUDICIAL RECORD MANAGEMENT</p>
                    <h1 class="hero-title" id="hero-heading">Every Case. Every Document. Accounted For.</h1>
                    <p class="hero-description">
                        A unified digital platform for secure case bundle tracking, document management, file movement and custody monitoring across Salem District Judiciary.
                    </p>
                    <div class="hero-actions">
                        <?php if ($staffLoginRoute !== null) : ?>
                            <a class="btn btn--gold hero-cta" href="<?php echo jt_escape($staffLoginRoute); ?>">
                                <span>Access Staff Portal</span>
                                <svg class="btn__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="5" y1="12" x2="19" y2="12"/>
                                    <polyline points="12 5 19 12 12 19"/>
                                </svg>
                            </a>
                        <?php else : ?>
                            <button
                                type="button"
                                class="btn btn--gold hero-cta"
                                data-staff-portal-trigger
                                aria-haspopup="dialog"
                                aria-controls="staff-portal-dialog"
                            >
                                <span>Access Staff Portal</span>
                                <svg class="btn__icon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                    <line x1="5" y1="12" x2="19" y2="12"/>
                                    <polyline points="12 5 19 12 12 19"/>
                                </svg>
                            </button>
                        <?php endif; ?>
                        <p class="hero-note">
                            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                <rect x="4" y="11" width="16" height="9" rx="2"/>
                                <path d="M8 11V7a4 4 0 0 1 8 0v4"/>
                            </svg>
                            <span>Restricted to authorised judicial personnel.</span>
                        </p>
                    </div>
                </div>

                <div class="hero-visual">
                    <div class="hero-visual__frame">
                        <img
                            src="<?php echo jt_escape($basePath); ?>assets/images/hero-record-tracking.svg"
                            alt="Diagram showing a judicial case bundle and individual document tagged with unique QR codes, moving through logged custody verification checkpoints"
                            width="560"
                            height="420"
                            class="hero-visual__image"
                        >
                    </div>
                </div>
            </div>
        </section>

        <!-- Section E: Core System Capabilities -->
        <section class="capabilities-section" id="system-overview" aria-labelledby="capabilities-heading">
            <div class="container">
                <div class="section-header">
                    <div class="section-header__rule" aria-hidden="true"></div>
                    <h2 class="section-header__title" id="capabilities-heading">Integrated Judicial Record Management</h2>
                    <p class="section-header__subtitle">
                        A structured platform designed to improve record traceability, accountability and administrative efficiency.
                    </p>
                </div>

                <div class="capabilities-grid">
                    <?php foreach ($capabilities as $capability) : ?>
                        <article class="capability-card">
                            <div class="capability-card__icon-box">
                                <?php echo jt_capability_icon($capability['icon']); ?>
                            </div>
                            <h3 class="capability-card__title"><?php echo jt_escape($capability['title']); ?></h3>
                            <p class="capability-card__description"><?php echo jt_escape($capability['description']); ?></p>
                        </article>
                    <?php endforeach; ?>
                </div>
            </div>
        </section>

<?php
require __DIR__ . '/../includes/footer.php';
