<?php
/**
 * @var \App\View\AppView $this
 * @var \Documents\Model\Entity\TravelOrdersMileage $mileage
 * @var string|null $redirect
 */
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
                ? '<button type="button" class="btn-small tonal" id="calculate-route">' .
                    __d('documents', 'Calculate distance') . '</button>' .
                    '<p class="helper-text">' . __d('documents', 'Example: Ljubljana - Koper - Ljubljana') .
                    ' · © <a href="https://openrouteservice.org/" target="_blank" rel="noopener">openrouteservice.org</a>' .
                    ' by HeiGIT · © <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener">OpenStreetMap contributors</a></p>' .
                    '<div id="route-result" role="status"></div>'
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
        const output = document.getElementById("route-result");
        button.addEventListener("click", async () => {
            const value = route.value.trim();
            if (!value || !confirm(<?= json_encode(__d('documents', 'Send these stops to openrouteservice?')) ?> + "\n" + value)) return;
            button.disabled = true;
            output.textContent = "…";
            request.elements.route.value = value;
            try {
                const response = await fetch(request.getAttribute("action"), {method: "POST", body: new FormData(request)});
                const data = await response.json();
                if (data.error) {
                    output.textContent = data.error;
                    return;
                }
                if (route.value.trim() !== value) {
                    output.textContent = "";
                    return;
                }
                output.textContent = data.stops.join(" → ") + " · " + data.km + " km";
                if (confirm(output.textContent + "\n" + <?= json_encode(__d('documents', 'Use this distance?')) ?>)) {
                    distance.value = data.km;
                    distance.dispatchEvent(new Event("change", {bubbles: true}));
                }
            } catch {
                output.textContent = <?= json_encode(__d('documents', 'Route unavailable. Check the stops or enter kilometres manually.')) ?>;
            } finally {
                button.disabled = false;
            }
        });
    })();
    </script>
<?php endif; ?>
