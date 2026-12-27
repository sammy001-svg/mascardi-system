<?php
/**
 * The company's Terms of Business, printed overleaf on the documents a
 * customer signs when they leave a vehicle with the workshop: the Quick
 * Assessment and the Client Service Assessment (CS).
 *
 * One copy of the wording, so the documents cannot drift apart. The company's
 * own wording, reproduced as given. It names the legal entity rather than the
 * company_name setting, which is a trading name and would not be the party to
 * these terms.
 *
 *   echo termsOfBusinessHtml(['sign' => true, 'client' => 'Jane Wanjiru', 'ref' => 'CS-0012']);
 *
 * On a sheet of its own, which is the "overleaf" the clauses themselves refer
 * to: several of them point back at the work and the address on the front, so
 * the two belong on two sides of one page. All nineteen clauses, then, with
 * 'sign', the customer's acceptance of them: their name, signature and date.
 */

if (!function_exists('termsOfBusinessClauses')) {

/** The nineteen clauses, in order. HTML: entities, no tags. */
function termsOfBusinessClauses(): array
{
    return [
        'Estimates are based on the current costs to the company of labour materials spare part. In the event of any increase in such costs, the company reserves the right to charge such increase to the customer. Any such increase exceeding 10% of the original estimate will be notified to the customer.',
        'Only the work described overleaf and any work reasonably incidental thereto will be done. Any additional work will be carried out on the express instructions of the customer and will be charged. In addition to the estimate given and on the terms and conditions here set out.',
        'The company is entitled to charge its usual garaging fees for any period during which a vehicle is on the company&rsquo;s premises though where a vehicle is collected within 3 days of notice that the vehicle is ready no charge for garaging will be levied.',
        'If the company decides it is impractical to carry out any of the work it is entitled to refrain from carrying out or completing the same and the company decision in this respect shall be final and binding on the customer. In such event the customer shall pay for such work as has been done by the company.',
        'The company will use its best endeavours to complete work within the time agreed but it is not liable for any loss or damage howsoever arising, occasioned directly or indirectly by delay.',
        'All work carried out must be paid for in cash against delivery unless otherwise agreed in writing by the company but the company reserves the right to demand deposit before commencing or continuing any work.',
        'The company shall not incur any liability howsoever arising in the event that a vehicle is delivered to a person whom the company reasonably believes is entitled to collect it.',
        'The company is not liable for any loss or damage howsoever arising to the vehicle or its contents whilst in the custody of the company.',
        'When any servant or agent of the company drives a customer&rsquo;s vehicle then he does so only as agent of the customer and the customer is deemed to have authorised the vehicle to be so driven and in no circumstance is such servant or agent permitted to drive a customer&rsquo;s vehicles otherwise than as his agent.',
        'The company assigns to the customer all rights in any warranty given by the manufacturer of any spare parts used and the company is under no further or other obligation to the customer except as set out in these terms and conditions.',
        'The company will only sub-contract any work as agent for the customer. The company accepts no liability whatsoever for such sub-contracted work.',
        'The company accepts no liability for claims (which must be in writing) made after fourteen days from date of delivery in respect of faults, bad workmanship or defective materials used.',
        'The company has a general lien on a vehicle for all monies owing to the company by the customer.',
        'The company may cancel all or any part of the work to be done if it is so prevented by reason of strike, riot, accident, fire, earthquake, war, Government restrictions or licences, quotas, exchange control restriction or any other circumstance beyond the control of the company.',
        'Any notice by the company to the customer at the address stated overleaf shall be deemed to have been received by the customer in the normal course of post.',
        'Any part replaced by the company in the course of repairs shall be wherever possible, be returned at the time of the delivery any case where not claimed by the customer within 14 days after such delivery shall become the company&rsquo;s absolute property and dispose off as scrap material.',
        'Under no circumstances whatsoever shall the company be liable for any contingent or consequential liability or loss resulting from or arising out of any defect in material or workmanship or howsoever arising.',
        'Unless otherwise agreed in writing by the company these terms and conditions override any other terms and conditions expressed or implied whether in any statute common law or otherwise and such other terms and conditions are hereby excluded and negated.',
        'If the customer&rsquo;s indebtedness to the company is not satisfied within the time provided, then the company may, having submitted notice, in writing to the last known address, dispose of the vehicle and its contents as provided for under the terms of the Disposal of Uncollected Goods Act of 1987.',
    ];
}

/**
 * The terms as a block of HTML with its own styles.
 *
 * Options:
 *   sign    bool    add the customer's acceptance under the clauses
 *   client  string  the customer's name, printed on the name line
 *   ref     string  the document the terms belong to (CS-0012)
 */
function termsOfBusinessHtml(array $o = []): string
{
    $h    = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $name = trim((string)($o['client'] ?? ''));
    $ref  = trim((string)($o['ref'] ?? ''));
    ob_start(); ?>
<style>
/* Small and tight because nineteen clauses have to fit on one sheet, with the
   customer's signature under them, and no clause is allowed to break across a
   page in the middle. 10.5px, not smaller: these are terms a customer is
   expected to actually read. */
.tob-page    { page-break-before: always; break-before: page; margin-top: 46px; padding-top: 26px; border-top: 2px solid #e2e8f0; color: #0f172a; }
.tob-title   { font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: 1.2px; text-align: center; color: #0f172a; margin-bottom: 12px; }
.tob-intro   { font-size: 11px; line-height: 1.55; color: #0f172a; margin: 0 0 12px; }
.tob-list    { font-size: 10.5px; line-height: 1.5; color: #1e293b; padding-left: 20px; margin: 0; }
.tob-list li { margin-bottom: 6px; page-break-inside: avoid; break-inside: avoid; }
.tob-accept  { margin-top: 14px; padding: 10px 12px 12px; border: 1.5px solid #cbd5e1; border-radius: 6px; page-break-inside: avoid; break-inside: avoid; }
.tob-accept-title { font-size: 10px; font-weight: 800; letter-spacing: .6px; text-transform: uppercase; color: #0f172a; margin-bottom: 4px; }
.tob-accept-text  { font-size: 10.5px; line-height: 1.5; color: #0f172a; margin: 0 0 22px; }
.tob-sign    { display: grid; grid-template-columns: 1.3fr 1.3fr 1fr; gap: 22px; }
.tob-line    { border-bottom: 1.2px solid #374151; height: 28px; margin-bottom: 4px; display: flex; align-items: flex-end; padding-bottom: 2px;
               font-size: 11.5px; font-weight: 700; color: #0f172a; }
.tob-sign span { font-size: 10px; font-weight: 700; color: #475569; }
@media print {
    /* On paper the page edge is the separator, so the rule goes. */
    .tob-page    { margin-top: 0; padding-top: 0; border-top: 0; }
    .tob-intro   { line-height: 1.5; margin-bottom: 10px; }
    .tob-list    { line-height: 1.45; }
    .tob-list li { margin-bottom: 4px; }
}
</style>
<div class="tob-page">
    <div class="tob-title">Terms of Business</div>
    <p class="tob-intro">
        MASCARDI VENTURES LTD., only accepts vehicles or parts thereof for repair,
        estimates, testing, garaging, sale, inspection or other purposes on the
        following terms and conditions.
    </p>
    <ol class="tob-list">
        <?php foreach (termsOfBusinessClauses() as $clause): ?>
        <li><?= $clause ?></li>
        <?php endforeach; ?>
    </ol>
    <?php if (!empty($o['sign'])): ?>
    <div class="tob-accept">
        <div class="tob-accept-title">Customer acceptance</div>
        <p class="tob-accept-text">
            I<?= $name !== '' ? ', <b>' . $h($name) . '</b>,' : '' ?> confirm that I have read, understood and accept the
            Terms of Business above, which apply to the vehicle and the work described overleaf<?= $ref !== '' ? ' (' . $h($ref) . ')' : '' ?>.
        </p>
        <div class="tob-sign">
            <div><div class="tob-line"></div><span>Customer signature</span></div>
            <div><div class="tob-line"><?= $h($name) ?></div><span>Name</span></div>
            <div><div class="tob-line"></div><span>Date</span></div>
        </div>
    </div>
    <?php endif; ?>
</div>
<?php
    return (string)ob_get_clean();
}

} // function_exists('termsOfBusinessClauses')
