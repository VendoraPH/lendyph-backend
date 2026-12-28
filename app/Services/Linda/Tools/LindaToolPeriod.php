<?php

namespace App\Services\Linda\Tools;

/** How a tool reads the period a question names. */
enum LindaToolPeriod
{
    /** Always as of today: period words are ignored, never refused or called unclear. */
    case None;

    /** Read when the question names one; with none, the tool decides (usually as of today). */
    case Optional;

    /** Figures over a period: a question that names none means this month. */
    case ThisMonth;
}
