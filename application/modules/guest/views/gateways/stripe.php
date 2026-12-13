<div id="stripe-checkout"></div>

<script>
    var stripe;
    $.getScript("https://js.stripe.com/v3/").done(() => {
        stripe = Stripe(<?php echo json_encode($stripe_api_key, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>);

        loadStripe().then(() => {
            $("#fullpage-loader").fadeOut(200);
        }).catch(showCheckoutError);
    });

    async function loadStripe() {
        const fetchClientSecret = async () => {
            const formData = new URLSearchParams();
            formData.append('<?php echo $this->security->get_csrf_token_name(); ?>', '<?php echo $this->security->get_csrf_hash(); ?>');
            
            const response = await fetch(<?php echo json_encode(site_url('guest/gateways/stripe/create_checkout_session/' . $invoice_url_key), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/x-www-form-urlencoded',
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: formData
            });

            // A refused request (the online payments switch was turned off after this page loaded, the invoice is
            // gone) is answered with an HTML page, which is not JSON.
            if (!response.ok) {
                throw new Error('The checkout session was refused (HTTP ' + response.status + ').');
            }

            return (await response.json()).clientSecret;
        }

        const checkout = await stripe.initEmbeddedCheckout({
            fetchClientSecret
        });

        checkout.mount('#stripe-checkout');
    }

    function showCheckoutError() {
        $("#fullpage-loader").fadeOut(200);
        $("#stripe-checkout")
            .append($('<div class="alert alert-danger">').text(<?php echo json_encode(trans('online_payment_error'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>))
            .append($('<a class="btn btn-default">').attr('href', <?php echo json_encode(site_url('guest/view/invoice/' . $invoice_url_key), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>).text(<?php echo json_encode(trans('back'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>));
    }
</script>
