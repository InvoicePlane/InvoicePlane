<form method="post" class="form-horizontal">

    <?php _csrf_field(); ?>

    <div id="headerbar">
        <h1 class="headerbar-title"><?php _trans('payment_method_form'); ?></h1>
        <?php $this->layout->load_view('layout/header_buttons'); ?>
    </div>

    <div id="content">

        <?php $this->layout->load_view('layout/alerts'); ?>

        <input class="hidden" name="is_update" type="hidden"
            <?php if ($this->mdl_payment_methods->form_value('is_update')) {
                echo 'value="1"';
            } else {
                echo 'value="0"';
            } ?>
        >

        <div class="form-group">
            <div class="col-xs-12 col-sm-2 text-right text-left-xs">
                <label for="payment_method_name" class="control-label">
                    <?php _trans('payment_method'); ?>:
                </label>
            </div>
            <div class="col-xs-12 col-sm-6">
                <input type="text" name="payment_method_name" id="payment_method_name" class="form-control"
                       value="<?php echo $this->mdl_payment_methods->form_value('payment_method_name', true); ?>" required>
            </div>
        </div>

        <div class="form-group">
            <div class="col-xs-12 col-sm-2 text-right text-left-xs">
                <label for="payment_method_typecode" class="control-label">
                    <?php _trans('payment_method_typecode'); ?>:
                </label>
            </div>
            <div class="col-xs-12 col-sm-6">
                <select name="payment_method_typecode" id="payment_method_typecode" class="form-control simple-select"
                        data-minimum-results-for-search="Infinity">
                    <option value="" <?php check_select($this->mdl_payment_methods->form_value('payment_method_typecode'), ''); ?>>
                        <?php _trans('payment_method_typecode_none'); ?>
                    </option>
                    <?php foreach ($this->mdl_payment_methods->payment_means_typecodes() as $typecode => $label) { ?>
                        <option value="<?php echo $typecode; ?>"
                            <?php check_select($this->mdl_payment_methods->form_value('payment_method_typecode'), $typecode); ?>>
                            <?php echo htmlsc($label); ?>
                        </option>
                    <?php } ?>
                </select>
                <p class="help-block"><?php _trans('payment_method_typecode_hint'); ?></p>
            </div>
        </div>

    </div>

</form>
