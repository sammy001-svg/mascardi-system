<?php
/* Client Service Assessment (CS) - its own page.

   Unlike VIP, PDI, MQC and Insurance, which share the parts checklist in
   add.php, the CS is the Quick Assessment: the same form, field for field, and
   the same printed report with the full Terms of Business for the customer to
   sign. So this page opens that form, marked as a CS (numbered CS-0001).
   ?id= edits one; ?booking_id=, ?car_id= and ?client_id= fill it in, as the
   assessment picker sends them. See modules/quick_assessments/_schema.php. */
$assessDesk = 'cs';
require __DIR__ . '/../quick_assessments/add.php';
