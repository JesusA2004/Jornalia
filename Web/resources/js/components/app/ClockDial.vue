<script setup lang="ts">
/**
 * Esfera de reloj decorativa (identidad Mr. Clock). Marca la hora real del
 * equipo: las manecillas parten de la hora actual y giran sólo con CSS, sin
 * temporizadores. Con «reducir movimiento» queda fija en la hora de carga.
 */
const now = new Date();
const seconds = now.getSeconds() + now.getMilliseconds() / 1000;
const minutes = now.getMinutes() + seconds / 60;
const hours = (now.getHours() % 12) + minutes / 60;

const hands = [
    { key: 'hour', from: hours * 30, period: 43200, length: 22, width: 3.5 },
    { key: 'minute', from: minutes * 6, period: 3600, length: 34, width: 2.5 },
];

const second = { from: seconds * 6, period: 60 };

const ticks = Array.from({ length: 60 }, (_, i) => ({
    angle: i * 6,
    major: i % 5 === 0,
}));
</script>

<template>
    <svg viewBox="0 0 100 100" aria-hidden="true" class="clock-dial">
        <circle
            cx="50"
            cy="50"
            r="48"
            fill="none"
            stroke="currentColor"
            stroke-opacity="0.12"
            stroke-width="0.4"
        />
        <line
            v-for="tick in ticks"
            :key="tick.angle"
            x1="50"
            :y1="tick.major ? 4.5 : 3.5"
            x2="50"
            :y2="tick.major ? 10 : 6"
            stroke="currentColor"
            :stroke-opacity="tick.major ? 0.55 : 0.18"
            :stroke-width="tick.major ? 0.9 : 0.4"
            stroke-linecap="round"
            :transform="`rotate(${tick.angle} 50 50)`"
        />
        <line
            v-for="hand in hands"
            :key="hand.key"
            class="clock-dial__hand"
            :style="{
                '--dial-from': `${hand.from}deg`,
                '--dial-period': `${hand.period}s`,
            }"
            x1="50"
            :y1="50 - hand.length"
            x2="50"
            y2="53"
            stroke="currentColor"
            :stroke-width="hand.width"
            stroke-linecap="round"
        />
        <g
            class="clock-dial__hand"
            :style="{
                '--dial-from': `${second.from}deg`,
                '--dial-period': `${second.period}s`,
            }"
        >
            <line
                x1="50"
                y1="9"
                x2="50"
                y2="58"
                stroke="var(--brand)"
                stroke-width="0.8"
                stroke-linecap="round"
            />
            <circle cx="50" cy="50" r="1.8" fill="var(--brand)" />
        </g>
    </svg>
</template>
