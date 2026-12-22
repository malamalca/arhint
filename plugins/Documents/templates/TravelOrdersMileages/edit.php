<?php
/**
 * @var \App\View\AppView $this
 * @var \Documents\Model\Entity\TravelOrdersMileage $mileage
 * @var string|null $redirect
 */
$calculateLabel = h(__d('documents', 'Calculate distance'));
$mileageEdit = [
    'title_for_layout' => $mileage->id
        ? __d('documents', 'Edit Mileage')
        : __d('documents', 'Add Mileage'),
    'form' => [
        'defaultHelper' => $this->Form,
        'pre' => '<div class="form">',
        'post' => '</div>',
        'lines' => [
            'form_start' => [
                'method' => 'create',
                'parameters' => ['model' => $mileage],
            ],
            'id' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'id'],
            ],
            'travel_order_id' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'travel_order_id'],
            ],
            'redirect' => [
                'method' => 'hidden',
                'parameters' => ['field' => 'redirect', 'options' => ['value' => $redirect ?? '']],
            ],
            'start_time' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'start_time',
                    'options' => [
                        'label' => __d('documents', 'Start Time') . ':',
                        'type' => 'datetime-local',
                        'step' => 60,
                        'value' => $mileage->start_time?->format('Y-m-d\TH:i'),
                    ],
                ],
            ],
            'end_time' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'end_time',
                    'options' => [
                        'label' => __d('documents', 'End Time') . ':',
                        'type' => 'datetime-local',
                        'step' => 60,
                        'value' => $mileage->end_time?->format('Y-m-d\TH:i'),
                    ],
                ],
            ],
            'route_start' => $distanceEnabled
                ? '<div style="display:grid;grid-template-columns:minmax(0,1fr) 40px;gap:8px;align-items:center">'
                : '',
            'road_description' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'road_description',
                    'options' => [
                        'label' => __d('documents', 'Road Description') . ':',
                        'type' => 'text',
                    ],
                ],
            ],
            'route' => $distanceEnabled
                ? '<button type="button" class="btn-small filled" id="calculate-route" ' .
                    'style="display:grid;place-items:center;width:40px;height:40px;padding:0" ' .
                    'title="' . $calculateLabel . '" aria-label="' . $calculateLabel . '">' .
                    '<svg aria-hidden="true" width="22" height="22" viewBox="0 0 24 24" fill="currentColor">' .
                    '<rect x="4" y="2" width="16" height="20" rx="2" fill="none" stroke="currentColor" stroke-width="2"/>' .
                    '<path d="M7 5h10v4H7zM7 11h2v2H7zm4 0h2v2h-2zm4 0h2v2h-2z' .
                    'M7 14.5h2v2H7zm4 0h2v2h-2zm4 0h2V20h-2zM7 18h6v2H7z"/></svg></button></div>' .
                    '<div id="route-error" role="alert" hidden></div>'
                : '',
            'route_hint' => $distanceEnabled
                ? '<div class="helper-text grey-text text-darken-1" style="font-size:0.85rem;margin-top:0.4rem">' . __d('documents', 'Example: Ljubljana - Koper - Ljubljana') .
                    ' · © <a style="color:inherit;text-decoration:underline" href="https://openrouteservice.org/" target="_blank" rel="noopener">openrouteservice.org</a>' .
                    ' by HeiGIT · © <a style="color:inherit;text-decoration:underline" href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a></div>'
                : '<p class="helper-text">' . __d('documents', 'Set ORS_API_KEY to enable driving distance calculation.') . '</p>',
            'distance_km' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'distance_km',
                    'options' => [
                        'label' => __d('documents', 'Distance (km)') . ':',
                        'type' => 'number',
                        'step' => '0.1',
                    ],
                ],
            ],
            'price_per_km' => [
                'method' => 'control',
                'parameters' => [
                    'field' => 'price_per_km',
                    'options' => [
                        'label' => __d('documents', 'Price / km') . ':',
                        'type' => 'number',
                        'step' => '0.01',
                    ],
                ],
            ],
            'estimate' => '<p><strong>' . __d('documents', 'Total') .
                '</strong> <output id="mileage-estimate" aria-live="polite">—</output></p>',
            'submit' => [
                'method' => 'submit',
                'parameters' => [
                    'label' => __d('documents', 'Save'),
                ],
            ],
            'form_end' => [
                'method' => 'end',
                'parameters' => [],
            ],
        ],
    ],
];

echo $this->Lil->form($mileageEdit, 'Documents.TravelOrdersMileages.edit');

?>
<script>
(() => {
    const output = document.getElementById("mileage-estimate");
    if (!output || output.dataset.bound) return;
    output.dataset.bound = "1";
    const {distance_km: km, price_per_km: rate} = output.closest("form").elements;
    const currency = new Intl.NumberFormat("sl-SI", {style: "currency", currency: "EUR"});
    const update = () => {
        const amount = km.valueAsNumber * rate.valueAsNumber;
        output.textContent = Number.isFinite(amount) ? currency.format(amount) : "—";
    };
    km.addEventListener("input", update);
    km.addEventListener("change", update);
    rate.addEventListener("input", update);
    update();
})();
</script>
<?php
if ($distanceEnabled) :
    // A separate protected request keeps all unrelated form inputs out of the route lookup.
    echo '<template id="route-template">';
    echo $this->Form->create(null, [
        'id' => 'route-request',
        'url' => ['action' => 'distance', $mileage->travel_order_id],
        'style' => 'display:none',
    ]);
    echo $this->Form->text('route');
    echo $this->Form->end() . '</template>';
    ?>
    <script>
    (() => {
        const button = document.getElementById("calculate-route");
        if (!button || button.dataset.bound) return;
        button.dataset.bound = "1";
        const route = button.form.elements.road_description;
        const distance = button.form.elements.distance_km;
        const request = document.getElementById("route-template").content.querySelector("form");
        const error = document.getElementById("route-error");
        button.addEventListener("click", async () => {
            const value = route.value.trim();
            if (!value || !confirm(<?= json_encode(__d('documents', 'Send these stops to openrouteservice?')) ?> + "\n" + value)) return;
            const previousDistance = distance.value;
            button.disabled = true;
            error.hidden = true;
            request.elements.route.value = value;
            try {
                const response = await fetch(request.getAttribute("action"), {method: "POST", body: new FormData(request)});
                const data = await response.json();
                if (route.value.trim() !== value || distance.value !== previousDistance) return;
                if (data.error) {
                    error.textContent = data.error;
                    error.hidden = false;
                    return;
                }
                if (!response.ok || !Number.isFinite(data.km)) throw new Error();
                distance.value = data.km;
                distance.dispatchEvent(new Event("input", {bubbles: true}));
                distance.dispatchEvent(new Event("change", {bubbles: true}));
            } catch {
                error.textContent = <?= json_encode(__d('documents', 'Route unavailable. Check the stops or enter kilometres manually.')) ?>;
                error.hidden = false;
            } finally {
                button.disabled = false;
            }
        });
        <?php if ($mileage->isNew() && $this->getRequest()->is('get') && $mileage->road_description) : ?>
        if (!distance.value) button.click();
        <?php endif; ?>
    })();
    </script>
<?php endif; ?>
