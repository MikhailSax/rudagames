<?php

test('the public schedule shows an empty state without upcoming games', function () {
    $this->get(route('home'))->assertOk()->assertSeeText('Пока нет предстоящих игр');
});
