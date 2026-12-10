<?php
/**
 * Public privacy policy — no auth required.
 *
 * Meta holds this address as the WhatsApp app's "Privacy Policy URL", so it
 * carries the same two obligations as its sibling, the deletion page: it must
 * open for somebody who has never logged in, and every sentence in it must be
 * true of what this system actually does.
 *
 * That second one is why the contents are not boilerplate. Each paragraph
 * below describes something the code really does — the Google tags in the
 * showroom header, the conversation tables behind the WhatsApp inbox, the
 * two SMS senders, the yard's own mail server. A policy that describes a
 * different business is worse than none: it is a published promise nobody is
 * keeping.
 */
require_once __DIR__ . '/../includes/functions.php';

$__companyName  = getSetting('company_name',    'Mascardi Showroom');
$__companyPhone = getSetting('company_phone',   '');
$__companyEmail = getSetting('company_email',   '');
$__whatsapp     = getSetting('whatsapp_number', $__companyPhone);
$__address      = getSetting('company_address', '');
$__address2     = getSetting('company_address_2', 'Westlands, Spring Valley');
$__waClean      = preg_replace('/[^0-9]/', '', $__whatsapp);
/* Only an address the business already publishes. admin_email is often
   somebody's own inbox, and this page is deliberately indexed. */
$__publicEmail  = trim((string)($__companyEmail ?: getSetting('admin_email', '')));

/* Both showrooms, as one list, because either of them may be blank.
   Written out separately the sentence came apart the moment the registered
   address was empty: "sells, buys and services vehicles and Westlands,
   Spring Valley" -- the second branch kept its conjunction after the first
   had taken the preposition away with it. */
$__branches = array_values(array_filter(array_map('trim', [$__address, $__address2])));
$__where    = $__branches ? ' from ' . implode(' and ', array_map('e', $__branches)) : '';

/* The date this text was last gone through, not the date the file was last
   touched. filemtime() would move on every deployment and claim a review that
   never happened. Change it by hand when the wording changes. */
const PRIVACY_REVIEWED = '2026-12-10';

/* One list, used for both the contents and the headings, so the two cannot
   disagree. A table of contents typed out separately from the sections it
   points at is wrong within one edit. */
$sections = [
    'collect'  => 'What we collect',
    'why'      => 'Why we hold it',
    'whatsapp' => 'WhatsApp, specifically',
    'sharing'  => 'Who else sees it',
    'cookies'  => 'Cookies and your browser',
    'keeping'  => 'How long we keep it',
    'security' => 'How we look after it',
    'rights'   => 'Your rights',
    'children' => 'Children',
    'changes'  => 'Changes to this policy',
    'contact'  => 'How to reach us',
];
/** Emit a section heading from the one list, so an id can never go missing. */
function legalH(string $id): void {
    global $sections;
    echo '<h2 class="dd-h2" id="' . e($id) . '" style="margin-top:34px;scroll-margin-top:92px">'
       . e($sections[$id] ?? $id) . '</h2>';
}

$pageTitle = 'Privacy Policy';
$metaDesc  = 'How ' . $__companyName . ' collects, uses and protects your personal '
           . 'information, including your WhatsApp conversation with us.';
include __DIR__ . '/header.php';

$legalTitle   = 'Privacy Policy';
$legalUpdated = date('j F Y', strtotime(PRIVACY_REVIEWED));
$legalLead    = 'This explains what ' . e($__companyName) . ' collects about you, why we hold '
              . 'it, who else ever sees it, and what you can tell us to do with it. It is '
              . 'written to be read rather than to be survived.';
$legalAside   = ['What matters most', [
    ['fa-ban',            'We do not sell your information, or share it for anyone else&rsquo;s marketing'],
    ['fa-brands fa-whatsapp', 'Your WhatsApp messages are kept against your record so the next person to help you can read them'],
    ['fa-trash-can',      'You can ask us to delete everything, at any time'],
    ['fa-envelope-open-text', 'You can ask us to stop messaging you and we will'],
]];
include __DIR__ . '/_legal.php';
?>

<section style="padding:50px 0 10px;background:#fff">
    <div class="container-xl">
        <div class="row g-5">

            <!-- ── The policy ─────────────────────────────────────────── -->
            <div class="col-lg-8">

                <p class="dd-p">
                    <?= e($__companyName) ?> sells, buys and services vehicles<?= $__where ?>.
                    We decide what happens to the information described here, which makes us
                    what the law calls the data controller for it. This policy covers this
                    website, our WhatsApp number, and the records we keep when you do business
                    with us.
                </p>

                <?php legalH('collect'); ?>
                <p class="dd-p">There are three different moments at which we end up holding something about you.</p>

                <?php foreach ([
                    ['fa fa-eye', '#64748b', 'When you simply look around this website',
                     'Our server records the usual things any web server records — the address
                      your connection comes from, which pages you opened, when, and what browser
                      you used. Separately, Google Analytics tells us how many people looked at
                      which vehicles. Your browser also remembers, on your own device and not on
                      ours, which vehicles you saved and whether you chose the dark theme. None
                      of this tells us your name.'],
                    ['fa fa-paper-plane', '#2563eb', 'When you get in touch',
                     'Whatever you type into an enquiry, a contact message, a service booking or
                      a viewing request: your name, phone number, email if you give one, the
                      vehicle you asked about and what you wrote. If you message us on WhatsApp,
                      the conversation itself — see below, because that one deserves its own
                      section.'],
                    ['fa fa-file-signature', '#d97706', 'When we do business together',
                     'If you buy, sell or service a vehicle with us we keep the records that
                      belong to that: your contact and billing details, the vehicle and its
                      registration, quotations, invoices, payments, and the job card describing
                      the work done. If you use the client portal we also hold your sign-in
                      details, with the password stored scrambled so nobody here can read it.'],
                ] as [$ico, $color, $title, $text]): ?>
                <div class="dd-item">
                    <div class="dd-ico" style="background:<?= $color ?>18">
                        <i class="<?= $ico ?>" style="color:<?= $color ?>"></i>
                    </div>
                    <div>
                        <div class="dd-item-h"><?= $title ?></div>
                        <p class="dd-item-p"><?= $text ?></p>
                    </div>
                </div>
                <?php endforeach; ?>

                <p class="dd-p" style="margin-top:18px">
                    We do not buy lists of people, and we do not collect anything about your
                    race, health, politics, religion or anything else of that kind.
                </p>

                <?php legalH('why'); ?>
                <ul class="dd-ul">
                    <li><strong>To answer you.</strong> If you ask about a vehicle we need a way
                        to reply, and a record of what was said so the next person to pick it up
                        is not starting again.</li>
                    <li><strong>To do what you asked us to do</strong> — sell you the vehicle,
                        service it, transfer the ownership, take the payment.</li>
                    <li><strong>Because the law requires it.</strong> Sales, payments and
                        ownership transfers generate records we are obliged to keep.</li>
                    <li><strong>To run and improve the business</strong> — knowing which vehicles
                        people look at tells us what to stock.</li>
                    <li><strong>To tell you about vehicles and offers</strong>, but only where
                        that is a reasonable thing to expect from a yard you have dealt with,
                        and never after you have told us to stop.</li>
                </ul>

                <?php legalH('whatsapp'); ?>
                <p class="dd-p">
                    We use <strong>WhatsApp</strong> to talk to customers, through Meta's
                    official WhatsApp Business API. Three things follow from that, and they are
                    worth saying plainly.
                </p>
                <ul class="dd-ul">
                    <li><strong>The conversation is kept on our side too.</strong> Messages you
                        send us, messages we send you, and any photographs or documents either
                        way are stored in our own system against your record — not only on a
                        salesperson's handset. That is deliberate: it is how the next colleague
                        to help you can see what was already promised.</li>
                    <li><strong>Meta carries the messages.</strong> WhatsApp is Meta's service
                        and the messages pass through it, under
                        <a href="https://www.whatsapp.com/legal/business-data-transfer-addendum" target="_blank" rel="noopener">Meta's own terms</a>.
                        We do not control what Meta does with the traffic on its network.</li>
                    <li><strong>Anyone on our team who answers the inbox can read the thread.</strong>
                        It is a shared business number, not a private chat with one person.</li>
                </ul>
                <p class="dd-p">
                    You can stop it at any time: block the number, reply <code>STOP</code>, or
                    ask us to delete the whole conversation on the
                    <a href="<?= BASE_URL ?>/showroom/data-deletion.php">Delete My Data</a> page.
                </p>

                <?php legalH('sharing'); ?>
                <p class="dd-p">
                    <strong>We do not sell your information, and we do not hand it to anyone
                    for their own marketing.</strong> It reaches other companies only where they
                    are doing a job for us, and only the part of it they need:
                </p>
                <ul class="dd-ul">
                    <li><strong>Meta</strong> — carries WhatsApp messages between us and you.</li>
                    <li><strong>Google</strong> — Analytics and Tag Manager, which tell us how the
                        website is used.</li>
                    <li><strong>Our SMS sender</strong> — passed your number and the text of the
                        message when we send you one.</li>
                    <li><strong>Our email and hosting providers</strong> — they run the mail
                        server and the machine this website sits on.</li>
                    <li><strong>Banks, insurers and the authorities</strong> — where a sale,
                        a payment or a transfer of ownership requires it.</li>
                </ul>
                <p class="dd-p">
                    Some of these are outside Kenya, which means your information may be handled
                    abroad. We will also disclose information where a court or the law obliges
                    us to, and we will tell you if that happens unless we are forbidden to.
                </p>

                <?php legalH('cookies'); ?>
                <ul class="dd-ul">
                    <li><strong>A session cookie</strong>, which keeps you signed in while you
                        are using the client portal. Without it, signing in cannot work.</li>
                    <li><strong>A &ldquo;remember me&rdquo; cookie</strong>, only if you tick that
                        box when signing in.</li>
                    <li><strong>Google Analytics cookies</strong>, which count visits. You can
                        refuse these in your browser's settings, or with any of the usual
                        blocking extensions, and the website will work exactly as before.</li>
                    <li><strong>Storage on your own device</strong> for the vehicles you save and
                        the theme you choose. That never leaves your browser and we cannot read
                        it; clearing your browser data removes it.</li>
                </ul>

                <?php legalH('keeping'); ?>
                <p class="dd-p">
                    We keep things for as long as the reason we collected them lasts, and not
                    longer. An enquiry that goes nowhere is kept while we might still reasonably
                    be talking about it. A conversation with a customer is kept for as long as
                    you are a customer. Records attached to a sale, a payment or a transfer of
                    ownership are kept for the period the law requires, which is longer than we
                    would otherwise choose and is not ours to shorten.
                </p>
                <div class="dd-note">
                    <i class="fa fa-scale-balanced" aria-hidden="true"></i>
                    <div>
                        <strong>Which is why &ldquo;delete everything&rdquo; sometimes cannot mean everything.</strong>
                        If you ask us to erase your data and some of it is attached to a completed
                        sale, we will delete everything else and tell you exactly what had to stay
                        and why. What stays is used for that purpose alone — never for marketing,
                        and never shared.
                    </div>
                </div>

                <?php legalH('security'); ?>
                <p class="dd-p">
                    Passwords are stored scrambled, so not even we can read yours. Access to
                    customer records is limited by role — a mechanic sees job cards, not your
                    payment history — and every change is recorded against the person who made
                    it. We will not pretend this makes anything impossible: no system is beyond
                    reach. If something does go wrong in a way that puts you at risk, we will
                    tell you and the Data Protection Commissioner.
                </p>

                <?php legalH('rights'); ?>
                <p class="dd-p">Under Kenya's Data Protection Act you may ask us to:</p>
                <ul class="dd-ul">
                    <li><strong>Show you what we hold</strong> about you, and where we got it.</li>
                    <li><strong>Correct it</strong> if it is wrong — a misspelt name, an old number.</li>
                    <li><strong>Delete it.</strong> There is a page for exactly this:
                        <a href="<?= BASE_URL ?>/showroom/data-deletion.php">Delete My Data</a>.</li>
                    <li><strong>Stop messaging you</strong>, whether by WhatsApp, SMS or email.
                        Say so once and that is the end of it.</li>
                    <li><strong>Give you a copy</strong> of what you gave us, in a form you can
                        take elsewhere.</li>
                </ul>
                <p class="dd-p">
                    None of this costs anything, we answer within 30 days, and we will not treat
                    you differently for asking. If you are not satisfied with how we handled it,
                    you may complain to the Office of the Data Protection Commissioner in Kenya.
                </p>

                <?php legalH('children'); ?>
                <p class="dd-p">
                    This website and our WhatsApp number are meant for adults buying and
                    servicing vehicles, and we do not knowingly collect anything about children.
                    If you believe we hold information about a child, tell us and we will remove it.
                </p>

                <?php legalH('changes'); ?>
                <p class="dd-p">
                    When this policy changes we update the date at the top of the page. If a
                    change actually affects what we do with your information — rather than
                    tidying the wording — we will say so on the website rather than leaving you
                    to notice.
                </p>

                <?php legalH('contact'); ?>
                <p class="dd-p">
                    Ask us anything about this policy, or about what we hold on you:
                </p>
                <ul class="dd-ul">
                    <?php if ($__publicEmail): ?>
                    <li><strong>Email</strong> —
                        <a href="mailto:<?= e($__publicEmail) ?>?subject=Privacy"><?= e($__publicEmail) ?></a></li>
                    <?php endif; ?>
                    <?php if ($__waClean): ?>
                    <li><strong>WhatsApp</strong> —
                        <a href="https://wa.me/<?= e($__waClean) ?>" target="_blank" rel="noopener"><?= e($__whatsapp) ?></a></li>
                    <?php endif; ?>
                    <?php if ($__companyPhone): ?>
                    <li><strong>Telephone</strong> —
                        <a href="tel:<?= e($__companyPhone) ?>"><?= e($__companyPhone) ?></a></li>
                    <?php endif; ?>
                    <?php if ($__branches): ?>
                    <li><strong>In person</strong> — <?= implode(', or ', array_map('e', $__branches)) ?></li>
                    <?php endif; ?>
                </ul>

                <div class="dd-sibs">
                    <a class="dd-sib" href="<?= BASE_URL ?>/showroom/data-deletion.php">
                        <i class="fa fa-trash-can"></i>Delete My Data</a>
                    <a class="dd-sib" href="<?= BASE_URL ?>/showroom/contact.php">
                        <i class="fa fa-comment-dots"></i>Contact Us</a>
                </div>
            </div>

            <!-- ── Contents ───────────────────────────────────────────── -->
            <div class="col-lg-4 d-none d-lg-block">
                <div class="dd-card" style="padding:22px">
                    <div style="font-size:10.5px;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:#94a3b8;margin-bottom:14px">
                        On this page
                    </div>
                    <nav>
                        <?php foreach ($sections as $id => $title): ?>
                        <a class="pp-toc" href="#<?= e($id) ?>"><?= e($title) ?></a>
                        <?php endforeach; ?>
                    </nav>
                    <?php if ($__publicEmail || $__waClean): ?>
                    <div style="border-top:1px solid #e2e8f0;margin-top:16px;padding-top:16px">
                        <div style="font-size:12.5px;color:#64748b;line-height:1.6;margin-bottom:12px">
                            Want it all deleted instead?
                        </div>
                        <a href="<?= BASE_URL ?>/showroom/data-deletion.php" class="dd-btn"
                           style="display:block;text-align:center;text-decoration:none">
                            <i class="fa fa-trash-can me-2"></i>Delete My Data</a>
                    </div>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>
</section>

<style>
.pp-toc {
    display: block; font-size: 13.5px; color: #475569; text-decoration: none;
    padding: 6px 0 6px 12px; border-left: 2px solid #e2e8f0; line-height: 1.5;
    transition: color .15s, border-color .15s;
}
.pp-toc:hover { color: #2563eb; border-left-color: #2563eb; }
</style>

<?php
/* None of the four phone tabs is this page, and the footer guesses "home" when
   a page does not say. An empty value says there is no tab to light. */
$showroomTab = '';
include __DIR__ . '/footer.php';
?>
