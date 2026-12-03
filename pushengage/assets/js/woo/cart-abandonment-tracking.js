(function ($) {
  const CartAbandonmentTracking = {
    lastCheckoutData: {},
    // Opt-in value the server last accepted ('1' or '0'), null before any.
    lastSavedOptin: null,
    // Opt-in value of the latest save sent or waiting to be sent, null when
    // none is outstanding.
    queuedOptin: null,
    // Saves run one at a time, so the server applies the choices in the
    // order the shopper made them.
    saveQueue: Promise.resolve(),
    timer: null,
    isLastCheckoutDataSame(data) {
      return JSON.stringify(this.lastCheckoutData) === JSON.stringify(data);
    },
    fieldIds: {
      billing_email: 'email',
      billing_first_name: 'billing-first_name',
      billing_last_name: 'billing-last_name',
      billing_city: 'billing-city',
      billing_company: 'billing-company',
      billing_country: 'billing-country',
      billing_address_1: 'billing-address_1',
      billing_address_2: 'billing-address_2',
      billing_state: 'billing-state',
      billing_postcode: 'billing-postcode',
      billing_phone: 'billing-phone',
      shipping_first_name: 'shipping-first_name',
      shipping_last_name: 'shipping-last_name',
      shipping_company: 'shipping-company',
      shipping_country: 'shipping-country',
      shipping_address_1: 'shipping-address_1',
      shipping_address_2: 'shipping-address_2',
      shipping_city: 'shipping-city',
      shipping_state: 'shipping-state',
      shipping_postcode: 'shipping-postcode',
      shipping_phone: 'shipping-phone',
    },

    // WhatsApp opt-in checkbox (see CheckoutOptin.php). Classic checkout
    // renders it as #pushengage_whatsapp_optin; on block checkout it is an
    // additional checkout field whose id ends in "pushengage-whatsapp-optin".
    optinSelector:
      '#pushengage_whatsapp_optin, input[type="checkbox"][id$="pushengage-whatsapp-optin"]',

    init() {
      var selector = Object.keys(this.fieldIds)
        .map((key) => {
          return '#' + key + ', #' + this.fieldIds[key];
        })
        .join(', ');
      selector += ', ' + this.optinSelector;

      $(document).on('change', selector, function () {
        CartAbandonmentTracking.maybeSendCheckoutData();
      });

      $(document.body).on('updated_checkout', function () {
        CartAbandonmentTracking.maybeSendCheckoutData();
      });

      setTimeout(function () {
        CartAbandonmentTracking.maybeSendCheckoutData();
      }, 1000);
    },

    // The opt-in the server will hold once every queued save has run.
    getLatestOptin() {
      return this.queuedOptin !== null ? this.queuedOptin : this.lastSavedOptin;
    },

    // Queue a save behind any that are still running. onSuccess runs only
    // when the server accepted it.
    save(data, onSuccess) {
      var optin = data.whatsapp_optin !== undefined ? data.whatsapp_optin : null;
      if (optin !== null) {
        this.queuedOptin = optin;
      }
      this.saveQueue = this.saveQueue.then(function () {
        return new Promise(function (resolve) {
          $.post(pushengageCartAbandonmentVars.ajaxurl, data)
            .done(function (response) {
              if (response.success) {
                if (optin !== null) {
                  CartAbandonmentTracking.lastSavedOptin = optin;
                }
                onSuccess();
              } else if (optin !== null && CartAbandonmentTracking.queuedOptin === optin) {
                CartAbandonmentTracking.queuedOptin = null;
              }
            })
            .fail(function () {
              // Nothing newer is queued: fall back to what the server holds,
              // so the same choice is sent again next time.
              if (optin !== null && CartAbandonmentTracking.queuedOptin === optin) {
                CartAbandonmentTracking.queuedOptin = null;
              }
            })
            .always(resolve);
        });
      });
    },

    isValidEmail(value) {
      var emailRegex = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/;
      return emailRegex.test(value);
    },

    isValidPhone(value) {
      return value.replace(/\D/g, '').trim().length >= 10;
    },

    // Current opt-in checkbox state: '1', '0', or null when it is not on
    // the page.
    getOptinValue() {
      var optinField = $(this.optinSelector).first();
      if (!optinField.length) {
        return null;
      }
      return optinField.prop('checked') ? '1' : '0';
    },

    // Save an opt-out even when the contact fields are not valid (yet), so
    // unticking the box always reaches the server, and drop any pending send
    // that still carries the earlier choice.
    maybeSendOptout() {
      if (this.getOptinValue() !== '0') {
        return;
      }
      clearTimeout(this.timer);
      // Compare with the latest queued choice, not the last saved one: an
      // opt-in still in flight would otherwise be the last word.
      if (this.getLatestOptin() === '0') {
        return;
      }
      this.save(
        {
          action: 'pushengage_save_cart_abandonment_data',
          nonce: pushengageCartAbandonmentVars.nonce,
          whatsapp_optin: '0',
        },
        function () {
          // The saved data no longer matches what was last sent, so the
          // next valid send (e.g. ticking the box again) must not be skipped.
          CartAbandonmentTracking.lastCheckoutData = {};
        },
      );
    },

    maybeSendCheckoutData() {
      var email = '';
      var emailField = pushengageCartAbandonmentVars.isBlockCheckout
        ? $('#email')
        : $('#billing_email');
      email = (emailField.val() || '').trim();
      if (!email || !this.isValidEmail(email)) {
        this.maybeSendOptout();
        return;
      }

      let billingPhone = '';
      let billingPhoneField = pushengageCartAbandonmentVars.isBlockCheckout
        ? $('#billing-phone')
        : $('#billing_phone');
      billingPhone = (billingPhoneField.val() || '').trim();

      let shippingPhone = '';
      let shippingPhoneField = pushengageCartAbandonmentVars.isBlockCheckout
        ? $('#shipping-phone')
        : $('#shipping_phone');
      shippingPhone = (shippingPhoneField.val() || '').trim();

      if (
        !(billingPhone && this.isValidPhone(billingPhone)) &&
        !(shippingPhone && this.isValidPhone(shippingPhone))
      ) {
        this.maybeSendOptout();
        return;
      }

      clearTimeout(this.timer);

      const data = {
        action: 'pushengage_save_cart_abandonment_data',
        nonce: pushengageCartAbandonmentVars.nonce,
      };

      Object.keys(this.fieldIds).forEach((key) => {
        var fieldId = pushengageCartAbandonmentVars.isBlockCheckout
          ? this.fieldIds[key]
          : key;
        var value = ($('#' + fieldId).val() || '').trim();
        if (value) {
          data[key] = value;
        }
      });

      // Send the opt-in state so the server records the customer's choice.
      // Reminders go only to carts with '1'; nothing is sent when the
      // checkbox is not on the page.
      var optin = this.getOptinValue();
      if (optin !== null) {
        data.whatsapp_optin = optin;
      }

      if (
        $(
          '.wc-block-checkout__use-address-for-billing input[type="checkbox"]',
        ).prop('checked')
      ) {
        var billingAndShippingFields = [
          ['billing_first_name', 'shipping_first_name'],
          ['billing_last_name', 'shipping_last_name'],
          ['billing_address_1', 'shipping_address_1'],
          ['billing_address_2', 'shipping_address_2'],
          ['billing_city', 'shipping_city'],
          ['billing_state', 'shipping_state'],
          ['billing_country', 'shipping_country'],
          ['billing_postcode', 'shipping_postcode'],
          ['billing_phone', 'shipping_phone'],
          ['billing_company', 'shipping_company'],
        ];

        billingAndShippingFields.forEach(([billingField, shippingField]) => {
          if (data[shippingField]) {
            data[billingField] = data[shippingField];
          }
        });
      }

      this.timer = setTimeout(function () {
        if (CartAbandonmentTracking.isLastCheckoutDataSame(data)) {
          return;
        }
        CartAbandonmentTracking.save(data, function () {
          CartAbandonmentTracking.lastCheckoutData = data;
        });
      }, 500);
    },
  };
  window.PushEngageWPPluginApp = window.PushEngageWPPluginApp || {};
  window.PushEngageWPPluginApp.CartAbandonmentTracking =
    CartAbandonmentTracking;

  CartAbandonmentTracking.init();
})(jQuery);
