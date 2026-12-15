<script setup lang="ts">
import { ref } from 'vue';
import { buildSelfPunch, usePunchSender } from '../composables/usePunchSender';
import { identify, KioskApiError } from '../lib/kioskApi';
import type {
    KioskCredentials,
    KioskIdentity,
    KioskPunchReceipt,
    PunchType,
} from '../types';
import CredentialsStep from './CredentialsStep.vue';
import FaceCapture from './FaceCapture.vue';
import PunchPicker from './PunchPicker.vue';

/**
 * Marcaje del propio colaborador: código (número + NIP) → rostro si la política
 * lo exige → tipo de marcaje → envío. Cada paso es un módulo intercambiable.
 */
const props = defineProps<{ useCamera: boolean }>();
const emit = defineEmits<{ done: [receipt: KioskPunchReceipt] }>();

const step = ref<'code' | 'face' | 'pick'>('code');
const credentials = ref<KioskCredentials | null>(null);
const identity = ref<KioskIdentity | null>(null);
const faceId = ref<string | null>(null);
const busy = ref(false);
const error = ref<string | null>(null);
const codeStep = ref<InstanceType<typeof CredentialsStep> | null>(null);
const { sending, error: sendError, submit } = usePunchSender();

async function onCredentials(c: KioskCredentials): Promise<void> {
    busy.value = true;
    error.value = null;
    try {
        identity.value = await identify(c);
        credentials.value = c;
        if (identity.value.face_required || props.useCamera) {
            if (!props.useCamera) {
                error.value =
                    'Tu registro exige rostro. Usa la cámara o la lista del gerente.';
                codeStep.value?.reset();

                return;
            }
            step.value = 'face';

            return;
        }
        step.value = 'pick';
    } catch (e) {
        error.value =
            e instanceof KioskApiError ? e.message : 'No se pudo identificar.';
        codeStep.value?.reset();
    } finally {
        busy.value = false;
    }
}

function onFace(id: string): void {
    faceId.value = id;
    step.value = 'pick';
}

function onFaceFailed(message: string): void {
    error.value = message;
    step.value = 'code';
}

async function onPick(type: PunchType): Promise<void> {
    if (!credentials.value) {
        return;
    }
    const receipt = await submit(
        buildSelfPunch(credentials.value, type, faceId.value),
    );
    if (receipt) {
        emit('done', receipt);
    }
}
</script>

<template>
    <CredentialsStep
        v-if="step === 'code'"
        ref="codeStep"
        title="Identifícate"
        :busy="busy"
        :error="error"
        @done="onCredentials"
    />
    <FaceCapture
        v-else-if="step === 'face' && credentials"
        :credentials="credentials"
        @verified="onFace"
        @failed="onFaceFailed"
    />
    <div v-else-if="identity" class="grid gap-6">
        <div class="text-center">
            <p class="text-sm text-white/60">Hola</p>
            <p class="text-3xl font-semibold text-white">
                {{ identity.employee_name }}
            </p>
        </div>
        <PunchPicker
            :allowed="identity.allowed"
            :expected="identity.next_type"
            :disabled="sending"
            @pick="onPick"
        />
        <p v-if="sendError" class="text-center text-lg text-red-300">
            {{ sendError }}
        </p>
    </div>
</template>
