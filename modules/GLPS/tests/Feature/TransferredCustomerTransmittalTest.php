<?php

namespace Tests\Feature;

use App\Models\DealerReceiptDocument;
use App\Models\LtoRecord;
use App\Models\ModelFeeReference;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Services\LtoRequestWorkflow;
use App\Services\RfpRates;
use Dompdf\Dompdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class TransferredCustomerTransmittalTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_receiving_area_registers_the_vehicle_and_the_origin_lto_delivers_it(): void
    {
        [$record, $rfp, $originStaff, $destinationStaff, $destinationSupervisor] = $this->acceptTransfer();
        $originSupervisor = $this->operator('SOUTH LUZON', User::ROLE_LTO_SUPERVISOR);
        $otherSupervisor = $this->operator('CEBU', User::ROLE_LTO_SUPERVISOR);
        $otherDestinationStaff = $this->operator('NCR');
        $item = $rfp->items()->sole();
        $registration = [$rfp, $item];
        $prepare = ['type' => 'transferred', 'record_ids' => [$record->id]];
        $plate = ['has_physical_plate' => true, 'physical_plate_confirmed' => true];
        $originalCr = ['has_original_cr' => true, 'original_cr_confirmed' => true];
        $registrationFiles = $this->registrationFiles();

        foreach ([$originSupervisor, $originStaff, $otherSupervisor, $otherDestinationStaff] as $viewer) {
            $this->actingAs($viewer)->postJson(route('rfp.registration.upload', $registration), $registrationFiles)
                ->assertForbidden();
            $this->patchJson(route('rfp.registration.original-cr', $registration), $originalCr)->assertForbidden();
            $this->patchJson(route('rfp.registration.physical-plate', $registration), $plate)->assertForbidden();
        }

        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.original-cr', $registration), $originalCr)->assertOk();
        $this->actingAs($destinationSupervisor)->postJson(route('customer-transmittals.store'), $prepare)->assertUnprocessable();

        $this->actingAs($destinationStaff)->post(route('rfp.registration.upload', $registration), $registrationFiles)
            ->assertSessionHasNoErrors();
        $this->actingAs($destinationSupervisor)->postJson(route('customer-transmittals.store'), $prepare)->assertUnprocessable();
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.physical-plate', $registration), $plate)->assertOk();
        $this->assertTrue($rfp->fresh()->registrationRequirementsComplete());
        $this->assertSame($destinationStaff->id, $record->fresh()->original_cr_confirmed_by);

        $destinationVehicle = $this->get(route('lto.show', $record))->assertOk()
            ->assertSeeInOrder(['id="section-transfer"', 'id="section-request"'], false);
        $this->assertTransferredRegistrationTimeline($destinationVehicle->viewData('timelineSteps'));
        $attempt = $this->postJson(route('customer-transmittals.store'), $prepare);
        $this->assertContains($attempt->getStatusCode(), [403, 422]);

        $this->actingAs($destinationSupervisor)->get(route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => 'transferred']))
            ->assertOk()
            ->assertSee($record->cs_no)
            ->assertDontSee('Prepare Return')
            ->assertSee('data-transmittal-type="transferred"', false)
            ->assertSee('data-transfer-origin-area="SOUTH LUZON"', false)
            ->assertSee('data-transmittal-group-prepare', false);
        $this->actingAs($destinationSupervisor)->get(route('customer-transmittals.create', $prepare))->assertOk()
            ->assertViewHas('type', 'transferred');
        $this->postJson(route('customer-transmittals.store'), [...$prepare, 'type' => 'cash'])->assertUnprocessable();
        $this->post(route('customer-transmittals.store'), $prepare)->assertSessionHasNoErrors();

        $form = $record->fresh()->customerTransmittal;
        $this->assertSame('transferred', $form->type);
        $this->assertSame('customer', $form->document_plan['destination']);
        $this->assertSame('NCR', $form->document_plan['from_area']);
        $this->assertSame('SOUTH LUZON', $form->document_plan['to_area']);
        $this->assertEqualsCanonicalizing(['or', 'cr_copy', 'original_cr', 'physical_plate'], $form->documentsForRecord($record));
        $this->assertSame($destinationSupervisor->id, $form->prepared_by);

        $index = route('customer-transmittals.index');
        $transferUnits = route('customer-transmittals.index', ['type' => 'transferred']);
        $transferForms = route('customer-transmittals.index', ['view' => 'forms', 'type' => 'transferred']);
        $pendingTransfers = route('customer-transmittals.index', ['transmittal_status' => 'pending_transit', 'type' => 'transferred']);
        $showForm = route('customer-transmittals.show', $form);
        $preview = route('customer-transmittals.preview', $form);
        $receipt = route('lto.receipt', [$record, 'transmittal_stage' => 'combined']);
        $confirmReceipt = route('lto.receipt-confirmation.update', $record);

        $this->actingAs($originSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 0)
            ->assertViewHas('transferCustomerPendingCount', 0);
        $this->get($transferUnits)->assertOk()->assertDontSee($record->cs_no);
        $this->get($transferForms)->assertOk()->assertDontSee($form->reference());
        $this->get($showForm)->assertNotFound();
        $this->get($preview)->assertNotFound();
        $this->get($receipt)->assertForbidden();
        $this->patchJson($confirmReceipt, $this->receivedItems(true))->assertForbidden();

        $this->actingAs($destinationSupervisor)->post(route('customer-transmittals.upload', $form), [
            'document' => $this->pdf('signed-transfer.pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($form->fresh()->isTransmitted());

        foreach ([$originSupervisor, $originStaff] as $viewer) {
            $dashboard = $this->actingAs($viewer)->get(route('dashboard'))->assertOk()
                ->assertViewHas('transferOutCount', 0)
                ->assertViewHas('transferInCount', 1)
                ->assertViewHas('transferCustomerPendingCount', 1)
                ->assertViewHas('transferCustomerCompletedCount', 0);
            $dashboardXpath = $this->xpath($dashboard->getContent());
            $transferCard = '//section[@aria-labelledby="dashboardTransfersTitle"]';
            $customerCard = '//section[@aria-labelledby="dashboardTransferCustomerTransmittalTitle"]';
            $transferIn = $transferCard.'//a[.//span[normalize-space(.)="Transfer in"]]';
            $this->assertSame('0', $dashboardXpath->evaluate('normalize-space('.$transferCard.'//a[.//span[normalize-space(.)="Transfer out"]]//span[@class="dashboard-ongoing-status-count"])'));
            $this->assertSame('1', $dashboardXpath->evaluate('normalize-space('.$transferIn.'//span[@class="dashboard-ongoing-status-count"])'));
            $this->assertSame(
                route('customer-transmittals.index', ['transmittal_status' => 'transfer_customer_pending']),
                $dashboardXpath->evaluate('string('.$transferIn.'/@href)')
            );
            $this->assertSame('1', $dashboardXpath->evaluate('normalize-space('.$customerCard.'//a[.//span[normalize-space(.)="Pending"]]//span[@class="dashboard-ongoing-status-count"])'));
            $this->patchJson(route('lto.original-cr.update', $record), $originalCr)->assertNotFound();
        }

        $this->get($index)->assertOk()->assertSee($record->cs_no);
        $mainPending = $this->get($pendingTransfers)->assertOk()->assertSee($record->cs_no)->getContent();
        $mainRow = '//tr[@data-record-id="'.$record->id.'"]';
        $this->assertStringContainsString('section=vehicle', $this->xpath($mainPending)->evaluate('string('.$mainRow.'/@data-row-href)'));
        $formsHtml = $this->get($transferForms)->assertOk()->assertSee($form->reference())->assertSee('Transfered Transmittal')->getContent();
        $formsXpath = $this->xpath($formsHtml);
        $formRow = $mainRow.'[@data-transmittal-id="'.$form->id.'"]';
        $this->assertStringContainsString('section=vehicle', $formsXpath->evaluate('string('.$formRow.'/@data-row-href)'));
        $this->assertSame('Awaiting Customer Confirmation', $formsXpath->evaluate('string('.$formRow.'/@data-transmittal-status-label)'));

        $receivingLabel = 'Open customer receiving for vehicle '.$record->cs_no;
        $originFormHtml = $this->get($showForm)->assertOk()->assertSee('Awaiting Customer Confirmation')->getContent();
        $receivingLink = $this->xpath($originFormHtml)->query('//a[@aria-label="'.$receivingLabel.'"]')->item(0);
        $this->assertInstanceOf(\DOMElement::class, $receivingLink);
        $this->assertSame($record->cs_no, trim($receivingLink->textContent));
        $this->assertStringContainsString('section=vehicle', $receivingLink->getAttribute('href'));
        $receivingHtml = $this->get($receivingLink->getAttribute('href'))->assertOk()->getContent();
        $receivingXpath = $this->xpath($receivingHtml);
        $focusedVehicle = '//section[@id="section-vehicle" and contains(concat(" ", normalize-space(@class), " "), " unified-show-section--focused ")]';
        $this->assertSame('Receipt Documents & Physical Receiving', $receivingXpath->evaluate('normalize-space('.$focusedVehicle.'//h3[@id="dealer-receipt-documents-title"])'));
        $this->assertSame('Document Transmittals', $receivingXpath->evaluate('normalize-space('.$focusedVehicle.'//h3[@id="transmittal-stages-title"])'));
        $this->get($preview)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $originVehicle = $this->get(route('lto.show', [$record, 'section' => 'request']))->assertOk()
            ->assertSee('Registration in NCR')
            ->assertSee('data-active-section="request"', false)
            ->assertSeeInOrder(['id="section-transfer"', 'id="section-request"', 'id="section-transmittal"'], false)
            ->assertDontSee($rfp->rfp_number)
            ->assertDontSee('TRANSFER CUSTOMER OR.pdf')
            ->assertDontSee('TRANSFER CUSTOMER CR.pdf');
        $originSteps = $originVehicle->viewData('timelineSteps');
        $this->assertTransferredRegistrationTimeline($originSteps);
        $summary = $this->xpath($originVehicle->getContent());
        foreach (['Official Receipt (OR)', 'Certificate of Registration (CR)'] as $document) {
            $this->assertSame('Uploaded', $summary->evaluate('normalize-space(//section[@id="section-request"]//dt[.="'
                .$document.'"]/following-sibling::dd)'));
        }
        $this->assertSame([
            'Registration Request Submitted in NCR',
            'Physical Plate, OR & CR Availability',
            'Registered',
            'Transfered Transmittal Back to SOUTH LUZON',
            'Customer Receipt in SOUTH LUZON',
        ], array_column(array_slice($originSteps, 4), 'title'));
        $this->assertSame(['completed', 'current'], array_column(array_slice($originSteps, -2), 'status'));

        $pending = route('customer-transmittals.index', ['transmittal_status' => 'transfer_customer_pending']);
        $completed = route('customer-transmittals.index', ['transmittal_status' => 'transfer_customer_completed']);
        $pendingHtml = $this->get($pending)->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('id="unifiedProcessingTable"', false)
            ->assertSee('data-dealer-receipt-controls', false)
            ->assertSee('Confirm Received by Customer')
            ->assertSee('id="dealer-receipt-confirm-modal"', false)
            ->assertDontSee('Confirm Customer Receipt')
            ->assertDontSee('aria-label="Customer transmittal status"', false)
            ->getContent();
        $pendingXpath = $this->xpath($pendingHtml);
        $this->assertSame(1, $pendingXpath->query('//tr[@data-record-id="'.$record->id.'"]//input[@type="checkbox" and @data-dealer-receipt-unit-box and not(@disabled)]')->length);
        $this->assertSame(0, $pendingXpath->query('//table[@id="unifiedProcessingTable"]//tbody//a[contains(normalize-space(.), "Confirm")]')->length);
        $rowHref = $pendingXpath->evaluate('string(//tr[@data-record-id="'.$record->id.'"]/@data-row-href)');
        $this->assertStringContainsString('section=vehicle', $rowHref);
        $this->assertStringContainsString('from=transmittals', $rowHref);
        $modalUrl = $pendingXpath->evaluate('string(//tr[@data-record-id="'.$record->id.'"]//input[@data-dealer-receipt-unit-box]/@data-modal-url)');
        $this->assertStringContainsString('section=vehicle', $modalUrl);
        $this->assertStringContainsString('modal=1', $modalUrl);
        $this->get($modalUrl)->assertOk()
            ->assertSee('class="gls-modal-embed"', false)
            ->assertSee('id="dealer-receipt-documents"', false)
            ->assertDontSee('class="gateway-sidebar"', false);
        $this->get($completed)->assertOk()->assertDontSee($record->cs_no);

        $this->actingAs($otherSupervisor)->get($showForm)->assertNotFound();
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferInCount', 0)
            ->assertViewHas('transferCustomerPendingCount', 0);
        $this->get($preview)->assertNotFound();
        $this->get($transferUnits)->assertOk()->assertDontSee($record->cs_no);
        $this->get($transferForms)->assertOk()->assertDontSee($form->reference());
        $this->actingAs($destinationSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 0)
            ->assertViewHas('transferCustomerPendingCount', 0);
        $this->get($showForm)->assertOk()->assertSee('Returned to SOUTH LUZON')
            ->assertDontSee('Awaiting Customer Confirmation')->assertDontSee($receivingLabel);
        $this->get($receipt)->assertForbidden();
        $this->patchJson($confirmReceipt, $this->receivedItems(true))->assertForbidden();

        $this->actingAs($originStaff)->get($receipt)->assertOk();
        $this->uploadCustomerReceipt($record);
        $receiptDoc = $record->dealerReceiptDocuments()->sole();
        $this->get(route('lto.receipt-documents.preview', [$record, $receiptDoc]))->assertOk();
        $this->patch(route('lto.receipt-confirmation.update', $record), $this->receivedItems(true))
            ->assertSessionHasNoErrors();

        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertSame($originStaff->id, $record->fresh()->dealer_receipt_updated_by);
        $dashboard = $this->actingAs($originSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 0)
            ->assertViewHas('transferCustomerPendingCount', 0)
            ->assertViewHas('transferCustomerCompletedCount', 1);
        $this->assertSame('0', $this->xpath($dashboard->getContent())->evaluate('normalize-space(//section[@aria-labelledby="dashboardTransfersTitle"]//a[.//span[normalize-space(.)="Transfer in"]]//span[@class="dashboard-ongoing-status-count"])'));
        $this->get($index)->assertOk()->assertSee($record->cs_no);
        $this->get($pendingTransfers)->assertOk()->assertDontSee($record->cs_no);
        $this->get(route('customer-transmittals.index', ['transmittal_status' => 'transmitted', 'type' => 'transferred']))
            ->assertOk()->assertSee($record->cs_no);
        $this->get($showForm)->assertOk()->assertDontSee('Awaiting Customer Confirmation');
        $this->get($pending)->assertOk()->assertDontSee($record->cs_no);
        $completedHtml = $this->get($completed)->assertOk()
            ->assertSee($record->cs_no)
            ->assertSee('id="unifiedProcessingTable"', false)
            ->assertDontSee('View Receipt')
            ->getContent();
        $completedXpath = $this->xpath($completedHtml);
        $this->assertSame(1, $completedXpath->query('//tr[@data-record-id="'.$record->id.'"]//input[@type="checkbox" and @data-dealer-receipt-unit-box and @disabled]')->length);
    }

    public function test_the_origin_area_sends_a_financed_transfer_original_cr_to_its_cnc_group(): void
    {
        [$record, $rfp, $originStaff, $destinationStaff, $destinationSupervisor] = $this->acceptTransfer(25000, 'CEBU');
        $registration = [$rfp, $rfp->items()->sole()];
        $originalCr = ['record_ids' => [$record->id], 'type' => 'original_cr'];
        $prepareCnc = route('customer-transmittals.create', $originalCr);
        $store = route('customer-transmittals.store');
        $bank = route('lto.bank-transmittal.update', $record);
        $bankConfirmation = ['completed' => true, 'confirmed' => true];
        $this->actingAs($destinationStaff)->patchJson(route('rfp.registration.original-cr', $registration), [
            'has_original_cr' => true, 'original_cr_confirmed' => true,
        ])->assertOk();
        $this->post(route('rfp.registration.upload', $registration), [
            ...$this->registrationFiles(), 'has_physical_plate' => true, 'physical_plate_confirmed' => true,
        ])->assertSessionHasNoErrors();

        $this->actingAs($destinationSupervisor)->postJson($store, $originalCr)->assertUnprocessable();
        $this->post($store, [
            'type' => 'transferred', 'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors();
        $customerForm = $record->fresh()->customerTransmittal;
        $this->assertEqualsCanonicalizing(['or', 'cr_copy', 'physical_plate'], $customerForm->documentsForRecord($record));
        $this->assertTrue($customerForm->vehicleSnapshot($record->id)['original_cr_for_cnc']);
        $returnShow = route('customer-transmittals.show', $customerForm);
        $this->get($returnShow)->assertOk()->assertSee('Yes (for CNC)')->assertDontSee($prepareCnc);
        $this->actingAs($originStaff)->get($prepareCnc)->assertRedirect();
        $this->postJson($store, $originalCr)->assertUnprocessable();

        $this->actingAs($destinationSupervisor)->post(route('customer-transmittals.upload', $customerForm), [
            'document' => $this->pdf('signed-transfer.pdf'),
        ])->assertSessionHasNoErrors();
        $this->postJson($store, $originalCr)->assertUnprocessable();
        $this->get($returnShow)->assertOk()->assertDontSee('Prepare Original CR Form');

        $this->actingAs($originStaff)->get($returnShow)->assertOk()->assertSee('Prepare Original CR Form');
        $this->get(route('lto.show', [$record, 'section' => 'vehicle']))->assertOk()->assertSee($prepareCnc);
        $this->uploadCustomerReceipt($record);
        $this->patchJson(route('lto.receipt-confirmation.update', $record), $this->receivedItems(true))->assertUnprocessable();
        $this->patch(route('lto.receipt-confirmation.update', $record), $this->receivedItems(false))->assertSessionHasNoErrors();
        $this->assertNull($record->fresh()->dealer_received_cr_at);
        $this->assertTrue($record->fresh()->dealerReceiptComplete());
        $this->assertFalse($record->fresh()->hasCompletedTransmittal());
        $this->get($returnShow)->assertOk()->assertSee('Prepare Original CR Form');

        $this->get($prepareCnc)->assertOk()->assertViewHas('type', 'original_cr')->assertViewHas('stepDestination', 'cnc');
        $this->post($store, $originalCr)->assertSessionHasNoErrors();
        $cncForm = $record->fresh()->originalCrTransmittal;
        $this->assertTrue($cncForm->isCncDestination());
        $this->assertSame(['original_cr'], $cncForm->documentsForRecord($record));
        $this->assertSame('CEBU', $cncForm->document_plan['origin_area']);
        $this->assertSame($originStaff->id, $cncForm->prepared_by);
        $cncShow = route('customer-transmittals.show', $cncForm);
        $upload = route('customer-transmittals.upload', $cncForm);
        $this->get($returnShow)->assertOk()->assertSee($upload);

        $this->actingAs($destinationStaff)->postJson($upload, ['document' => $this->pdf('wrong-area.pdf')])->assertForbidden();
        $this->actingAs($destinationSupervisor)->get($returnShow)->assertOk()->assertDontSee($upload);
        $this->postJson($upload, ['document' => $this->pdf('wrong-area.pdf')])->assertForbidden();

        $cnc = $this->operator(User::CNC_VISMIN, User::ROLE_CNC);
        $otherCnc = $this->operator(User::CNC_LUZON, User::ROLE_CNC);
        $this->actingAs($cnc)->patchJson($bank, $bankConfirmation)->assertUnprocessable();
        $this->actingAs($otherCnc)->get($cncShow)->assertNotFound();

        $this->actingAs($originStaff)->post($upload, [
            'document' => $this->pdf('signed-cnc.pdf'),
        ])->assertSessionHasNoErrors();
        $this->assertTrue($cncForm->fresh()->isTransmitted());
        $this->assertSame($originStaff->id, $cncForm->fresh()->uploaded_by);

        $this->get($returnShow)->assertOk()->assertSee('Awaiting CNC Confirmation');
        $this->assertFalse($record->fresh()->hasCompletedTransmittal());
        $bankPendingSteps = $this->get(route('lto.show', $record))->assertOk()->viewData('timelineSteps');
        $this->assertSame(['completed', 'current'], array_column(array_slice($bankPendingSteps, -2), 'status'));

        $this->actingAs($otherCnc)->patchJson($bank, $bankConfirmation)->assertNotFound();
        $this->actingAs($cnc)->get($cncShow)->assertOk();
        $this->get($returnShow)->assertNotFound();
        $this->patchJson($bank, $bankConfirmation)->assertOk();
        $this->assertTrue($record->fresh()->hasBankTransmittalCompleted());
        $this->assertTrue($record->fresh()->hasCompletedTransmittal());
        $completedSteps = $this->actingAs($originStaff)->get(route('lto.show', $record))->assertOk()->viewData('timelineSteps');
        $this->assertSame(['Original CR Transmittal to CNC', 'CNC Bank Transmittal'], array_column(array_slice($completedSteps, -2), 'title'));
        $this->assertSame(array_fill(0, count($completedSteps), 'completed'), array_column($completedSteps, 'status'));
    }

    private function assertTransferredRegistrationTimeline(array $steps): void
    {
        $this->assertSame(range(1, count($steps)), array_column($steps, 'step_number'));
        $this->assertSame('completed', $steps[5]['status']);
        $this->assertSame([
            'Physical Plate Available' => 'Yes',
            'Official Receipt (OR)' => 'Uploaded',
            'Certificate of Registration (CR)' => 'Uploaded',
            'Original CR Copy' => 'Confirmed',
        ], $steps[5]['requirements']);
        $this->assertSame('Registered', $steps[6]['title']);
        $this->assertSame('completed', $steps[6]['status']);
    }

    private function acceptTransfer(int $balance = 0, string $originArea = 'SOUTH LUZON'): array
    {
        ModelFeeReference::create(['brand' => 'HONDA', 'model' => 'CITY', 'region' => 'NCR', 'lto_fee' => 1000]);
        $originStaff = $this->operator($originArea);
        $destinationStaff = $this->operator('NCR');
        $destinationSupervisor = $this->operator('NCR', User::ROLE_LTO_SUPERVISOR);
        $record = LtoRecord::create([
            'brand' => 'HONDA', 'model' => 'CITY', 'cs_no' => 'TRANSFER-'.(LtoRecord::count() + 1),
            'customer' => 'TRANSFER CUSTOMER', 'region' => $originArea, 'branch' => $originArea,
            'engine_no' => 'ENGINE001', 'chassis_no' => 'CHASSIS001',
            'status' => 'Encoded', 'yana_status' => 'For Request', 'created_by' => $originStaff->id,
            'outstanding_balance' => $balance,
        ]);

        $this->actingAs($originStaff)->post(route('transfers.store'), [
            'target_type' => 'vehicle', 'target_id' => $record->id, 'to_area' => 'NCR',
        ])->assertSessionHas('success');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 1)
            ->assertViewHas('transferInCount', 0);
        $this->actingAs($destinationSupervisor)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 1);
        $this->post(route('transfers.accept', $record->transferRequests()->sole()), [
            'assigned_to' => $destinationStaff->id,
        ])->assertSessionHas('success');
        $this->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferInCount', 0);
        $this->actingAs($originStaff)->get(route('dashboard'))->assertOk()
            ->assertViewHas('transferOutCount', 0)
            ->assertViewHas('transferInCount', 0)
            ->assertViewHas('transferCustomerPendingCount', 0);

        $this->actingAs($destinationStaff)->post(route('rfp.store'), [
            'request_type' => LtoRequestWorkflow::REGISTRATION, 'brand' => 'HONDA', 'from_region' => 'NCR',
            'payment_mode' => 'Check', 'check_pay_to' => RfpRates::forArea('NCR')['payee'],
            'record_ids' => [$record->id],
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        return [$record->fresh(), PaymentRequest::sole(), $originStaff, $destinationStaff, $destinationSupervisor];
    }

    private function uploadCustomerReceipt(LtoRecord $record): void
    {
        $this->post(route('lto.receipt-documents.upload', $record), [
            'transmittal_stage' => 'combined', 'document_type' => DealerReceiptDocument::SIGNED_RECEIPT,
            'document' => $this->pdf('signed-receipt.pdf'),
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function receivedItems(bool $originalCr): array
    {
        return [
            'transmittal_stage' => 'combined', 'received_or' => true, 'received_cr_photocopy' => true,
            'received_cr' => $originalCr, 'received_plate' => true, 'dealer_received_by' => LtoRecord::RECEIVED_BY_CUSTOMER,
        ];
    }

    private function registrationFiles(): array
    {
        $identity = '<p>ADDRESS: 123 SAMPLE STREET</p><p>PLATE NO: ABC 1234</p><p>FILE NO: 001234567890</p>';

        return [
            'official_receipt' => $this->registrationPdf('TRANSFER CUSTOMER OR.pdf',
                '<h1>OFFICIAL RECEIPT</h1><p>RECEIVED FROM: TRANSFER CUSTOMER</p>'.$identity,
            ),
            'certificate_of_registration' => $this->registrationPdf('TRANSFER CUSTOMER CR.pdf',
                '<h1>CERTIFICATE OF REGISTRATION</h1><p>REGISTERED OWNER: TRANSFER CUSTOMER</p>'.$identity
                .'<p>ENGINE NO.: ENGINE001</p><p>CHASSIS NO.: CHASSIS001</p>',
            ),
        ];
    }

    private function registrationPdf(string $name, string $html): UploadedFile
    {
        $pdf = new Dompdf;
        $pdf->loadHtml($html);
        $pdf->render();

        return UploadedFile::fake()->createWithContent($name, $pdf->output());
    }

    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    }

    private function operator(string $area, string $role = User::ROLE_LTO_STAFF): User
    {
        return User::factory()->create(['role' => $role, 'region' => $area, 'status' => 'active']);
    }

    private function xpath(string $html): \DOMXPath
    {
        $dom = new \DOMDocument;
        @$dom->loadHTML($html);

        return new \DOMXPath($dom);
    }
}
