<?php

declare(strict_types=1);

namespace HaoAgent\Core\Loop;

final class MessageQueue implements Inbox
{
    use QueuesMessages;
}
